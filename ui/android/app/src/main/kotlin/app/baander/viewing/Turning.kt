package app.baander.viewing

import android.app.Activity
import android.content.Context
import android.content.pm.ActivityInfo
import android.provider.Settings
import android.view.OrientationEventListener
import androidx.activity.compose.LocalActivity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.MutableState
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.platform.LocalView
import androidx.core.view.WindowCompat
import androidx.core.view.WindowInsetsCompat
import androidx.core.view.WindowInsetsControllerCompat
import kotlinx.coroutines.awaitCancellation

/** How a person has asked the picture to lie, whichever way they hold the phone. */
enum class Turn(internal val orientation: Int) {
    /** As the phone is held. */
    Free(ActivityInfo.SCREEN_ORIENTATION_UNSPECIFIED),
    Sideways(ActivityInfo.SCREEN_ORIENTATION_SENSOR_LANDSCAPE),
    Upright(ActivityInfo.SCREEN_ORIENTATION_SENSOR_PORTRAIT),
}

/** Turns the screen as asked. Once the phone is held that way, the screen follows the phone again. */
@Composable
fun rememberTurn(): MutableState<Turn> {
    val turn = rememberSaveable { mutableStateOf(Turn.Free) }
    val activity = LocalActivity.current ?: return turn
    DisposableEffect(turn.value) {
        activity.requestedOrientation = turn.value.orientation
        val hand = if (turn.value == Turn.Free) null else Hand(activity) { if (it == turn.value) turn.value = Turn.Free }
        hand?.enable()
        onDispose { hand?.disable() }
    }
    DisposableEffect(activity) {
        onDispose { if (!activity.isChangingConfigurations) activity.requestedOrientation = Turn.Free.orientation }
    }
    return turn
}

/** Tells how the phone is held, unless its screen does not follow that: then only the person can ask for another turn. */
private class Hand(private val context: Context, private val held: (Turn) -> Unit) : OrientationEventListener(context) {
    override fun onOrientationChanged(degrees: Int) {
        if (degrees == ORIENTATION_UNKNOWN) return
        if (Settings.System.getInt(context.contentResolver, Settings.System.ACCELEROMETER_ROTATION, 0) == 0) return
        val fromUpright = minOf(degrees, 360 - degrees)
        when (fromUpright) {
            in 0..25, in 155..180 -> held(Turn.Upright)
            in 65..115 -> held(Turn.Sideways)
        }
    }
}

/** The screen stays on while a film [plays]. Its clock is light on the dark page, and is gone while the picture [fills] it. */
@Composable
fun FilmWindow(plays: Boolean, fills: Boolean) {
    val view = LocalView.current
    DisposableEffect(view, plays) {
        view.keepScreenOn = plays
        onDispose { view.keepScreenOn = false }
    }
    val bars = LocalActivity.current?.let { barsOf(it) } ?: return
    // After the activity has colored them for its look, which it does when it begins.
    LaunchedEffect(bars) {
        val wasLight = bars.isAppearanceLightStatusBars
        try {
            bars.isAppearanceLightStatusBars = false
            bars.isAppearanceLightNavigationBars = false
            awaitCancellation()
        } finally {
            bars.isAppearanceLightStatusBars = wasLight
            bars.isAppearanceLightNavigationBars = wasLight
        }
    }
    SystemBars(areGone = fills, WindowInsetsControllerCompat.BEHAVIOR_SHOW_TRANSIENT_BARS_BY_SWIPE)
}

/**
 * The clock and the handles of Android, for as long as a page fills the window. They come back with the next page. With
 * the default [behavior] the gesture for Back works while they are gone, and with the other one it only shows them.
 */
@Composable
internal fun SystemBars(areGone: Boolean, behavior: Int = WindowInsetsControllerCompat.BEHAVIOR_DEFAULT) {
    val bars = LocalActivity.current?.let { barsOf(it) } ?: return
    DisposableEffect(bars, areGone) {
        bars.systemBarsBehavior = behavior
        if (areGone) bars.hide(WindowInsetsCompat.Type.systemBars())
        onDispose { bars.show(WindowInsetsCompat.Type.systemBars()) }
    }
}

private fun barsOf(activity: Activity) = WindowCompat.getInsetsController(activity.window, activity.window.decorView)
