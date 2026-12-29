package app.baander.viewing

import android.view.accessibility.AccessibilityManager
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalAccessibilityManager
import androidx.compose.ui.platform.LocalContext
import kotlinx.coroutines.delay

/** The controls over a picture or a page that fills the window. They go away by themselves unless something [stays]. */
@Stable
internal class Controls(private val stays: () -> Boolean) {
    var isAsked by mutableStateOf(true)

    /** Counts what a person does with them, which keeps them there. */
    var touches by mutableIntStateOf(0)
        private set
    val isShown get() = isAsked || stays()

    fun touch() {
        isAsked = true
        touches++
    }

    fun toggle() = if (isShown) isAsked = false else touch()
}

/** The controls go [time] after the last touch, and stay without one. [staysFor] says that a person still needs them. */
@Composable
internal fun rememberControls(staysFor: Boolean, time: Long?): Controls {
    val stays = rememberUpdatedState(staysFor || time == null)
    val controls = remember { Controls { stays.value } }
    LaunchedEffect(controls.isShown, controls.touches, staysFor, time) {
        controls.isAsked = controls.isShown
        if (!controls.isShown || staysFor || time == null) return@LaunchedEffect
        delay(time)
        controls.isAsked = false
    }
    return controls
}

/** A finger on this keeps the [controls] there. */
internal fun Modifier.keepsThere(controls: Controls): Modifier = pointerInput(controls) {
    awaitPointerEventScope {
        while (true) {
            awaitPointerEvent(PointerEventPass.Initial)
            controls.touch()
        }
    }
}

/** How long controls stay that need [millis] by themselves, or null while a screen reader is on, for which they always do. */
@Composable
internal fun rememberControlsTime(millis: Long = 4_000): Long? {
    val android = LocalContext.current.getSystemService(AccessibilityManager::class.java)
    if (android.isTouchExplorationEnabled) return null
    return LocalAccessibilityManager.current?.calculateRecommendedTimeoutMillis(millis, containsIcons = true, containsControls = true) ?: millis
}
