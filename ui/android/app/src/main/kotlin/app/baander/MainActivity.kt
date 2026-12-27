package app.baander

import android.content.pm.PackageManager
import android.graphics.Color
import android.os.Bundle
import android.view.KeyEvent
import androidx.activity.ComponentActivity
import androidx.activity.SystemBarStyle
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.viewModels
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.text.BasicText
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.colorResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.sp
import androidx.lifecycle.createSavedStateHandle
import androidx.lifecycle.viewmodel.initializer
import androidx.lifecycle.viewmodel.viewModelFactory
import app.baander.design.Mood
import app.baander.platform.LocalNetwork
import app.baander.platform.ServerSearch
import app.baander.playback.Media3Player
import app.baander.playback.video.FilmPicture
import app.baander.settings.AppearanceModel
import app.baander.settings.LookStore
import app.baander.start.StartModel

class MainActivity : ComponentActivity() {
    private val app get() = application as BaanderApplication
    private val factory = viewModelFactory {
        initializer {
            StartModel(app.core, app.services.keyStores.first(), LocalNetwork(app), ServerSearch(), app.http.dns, createSavedStateHandle())
        }
        initializer { AppearanceModel(app.core, LookStore(app)) }
        initializer { PersonalModels(app.core) }
    }
    private val start: StartModel by viewModels { factory }
    private val appearance: AppearanceModel by viewModels { factory }
    private val personal: PersonalModels by viewModels { factory }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // It hears of each page that appears from now on.
        app.playback
        // The pages for a remote and for several people do not exist yet.
        if (packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK)) return showName()
        showSystemBars(onDark = true)
        val film = (app.services.player as Media3Player).film
        setContent {
            val isDark = appearance.look.moodShown(isSystemInDarkTheme()) == Mood.Dark
            LaunchedEffect(isDark) { showSystemBars(isDark) }
            App(start, appearance, personal) { modifier, covered -> FilmPicture(film, modifier, covered) }
        }
    }

    /** While another device plays, the keys change the volume there, and otherwise Android changes that of this one. */
    override fun onKeyDown(keyCode: Int, event: KeyEvent): Boolean {
        val step = volumeStep(keyCode) ?: return super.onKeyDown(keyCode, event)
        return personal.playing?.changeVolume(step) == true || super.onKeyDown(keyCode, event)
    }

    override fun onKeyUp(keyCode: Int, event: KeyEvent): Boolean =
        volumeStep(keyCode) != null && personal.playing?.isElsewhere == true || super.onKeyUp(keyCode, event)

    private fun volumeStep(keyCode: Int): Double? = when (keyCode) {
        KeyEvent.KEYCODE_VOLUME_UP -> 0.05
        KeyEvent.KEYCODE_VOLUME_DOWN -> -0.05
        else -> null
    }

    /** The clock and the back handle lie on the page, so they take the color that shows there. */
    private fun showSystemBars(onDark: Boolean) {
        val style = if (onDark) SystemBarStyle.dark(Color.TRANSPARENT) else SystemBarStyle.light(Color.TRANSPARENT, Color.TRANSPARENT)
        enableEdgeToEdge(style, style)
    }

    private fun showName() = setContent {
        Box(Modifier.fillMaxSize(), contentAlignment = Alignment.Center) {
            BasicText(stringResource(R.string.app_name), style = TextStyle(colorResource(R.color.foreground), 34.sp))
        }
    }
}
