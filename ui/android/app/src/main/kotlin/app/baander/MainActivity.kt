package app.baander

import android.annotation.SuppressLint
import android.os.Build
import android.os.Bundle
import android.view.KeyEvent
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.activity.viewModels
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.runtime.LaunchedEffect
import androidx.core.view.WindowCompat
import androidx.lifecycle.createSavedStateHandle
import androidx.lifecycle.viewmodel.initializer
import androidx.lifecycle.viewmodel.viewModelFactory
import app.baander.design.Mood
import app.baander.library.pictureMemory
import app.baander.platform.LocalNetwork
import app.baander.platform.ServerSearch
import app.baander.playback.Media3Player
import app.baander.playback.video.FilmPicture
import app.baander.settings.AppearanceModel
import app.baander.settings.LookStore
import app.baander.start.StartModel
import app.baander.tv.Curtain
import app.baander.tv.HouseholdModel
import app.baander.tv.TvApp

class MainActivity : ComponentActivity() {
    private val app get() = application as BaanderApplication
    private val factory = viewModelFactory {
        initializer {
            StartModel(app.core, app.services.keyStores.first(), LocalNetwork(app), ServerSearch(), app.http.dns, createSavedStateHandle())
        }
        initializer { AppearanceModel(app.core, LookStore(app)) }
        initializer { PersonalModels(app.core, app.pictureMemory, isShared = app.isTv) }
        initializer { HouseholdModel(app.core, app.services.keyStores.first(), LocalNetwork(app), ServerSearch(), app.http.dns) }
    }
    private val start: StartModel by viewModels { factory }
    private val appearance: AppearanceModel by viewModels { factory }
    private val personal: PersonalModels by viewModels { factory }
    private val household: HouseholdModel by viewModels { factory }

    /** Only a TV has one. */
    private var curtain: Curtain? = null

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // It hears of each page that appears from now on.
        app.playback
        val film = (app.services.player as Media3Player).film
        if (app.isTv) {
            val curtain = Curtain(this, household, app.playback.isUpToDate).also { curtain = it }
            return setContent { TvApp(household, personal, curtain::open) { modifier, covered -> FilmPicture(film, modifier, covered) } }
        }
        // `enableEdgeToEdge` of androidx.activity would style the bars anew on each change of the configuration.
        WindowCompat.enableEdgeToEdge(window)
        if (Build.VERSION.SDK_INT >= Build.VERSION_CODES.Q) window.isNavigationBarContrastEnforced = false
        showSystemBars(onDark = true)
        setContent {
            val isDark = appearance.look.moodShown(isSystemInDarkTheme()) == Mood.Dark
            LaunchedEffect(isDark) { showSystemBars(isDark) }
            App(start, appearance, personal) { modifier, covered -> FilmPicture(film, modifier, covered) }
        }
    }

    // Every activity has this function. The restriction is on the way AndroidX overrides it.
    @SuppressLint("RestrictedApi")
    override fun dispatchKeyEvent(event: KeyEvent): Boolean =
        curtain?.isClosed == true || !app.isTv && personal.takes(event, currentFocus) || super.dispatchKeyEvent(event)

    /** While another device plays, the keys change the volume there, and otherwise Android changes that of this one. */
    override fun onKeyDown(keyCode: Int, event: KeyEvent): Boolean {
        val step = volumeStep(keyCode) ?: return super.onKeyDown(keyCode, event)
        return personal.playing?.changeVolume(step) == true || super.onKeyDown(keyCode, event)
    }

    override fun onKeyUp(keyCode: Int, event: KeyEvent): Boolean {
        if (keyCode == KeyEvent.KEYCODE_ESCAPE && onBackPressedDispatcher.hasEnabledCallbacks()) {
            // A keyboard has no Back. Unlike that it never leads out of the app.
            onBackPressedDispatcher.onBackPressed()
            return true
        }
        return volumeStep(keyCode) != null && personal.playing?.isElsewhere == true || super.onKeyUp(keyCode, event)
    }

    private fun volumeStep(keyCode: Int): Double? = when (keyCode) {
        KeyEvent.KEYCODE_VOLUME_UP -> 0.05
        KeyEvent.KEYCODE_VOLUME_DOWN -> -0.05
        else -> null
    }

    /** The clock and the back handle lie on the page, so they take the color that shows there. */
    private fun showSystemBars(onDark: Boolean) = WindowCompat.getInsetsController(window, window.decorView).run {
        isAppearanceLightStatusBars = !onDark
        isAppearanceLightNavigationBars = !onDark
    }
}
