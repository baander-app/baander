package app.baander.diagnostics

import android.content.Intent
import android.os.Bundle
import android.os.HandlerThread
import android.util.Log
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.text.BasicText
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.unit.sp
import androidx.lifecycle.lifecycleScope
import app.baander.BaanderApplication
import app.baander.client.BaanderClient
import app.baander.client.ClientFailure
import app.baander.client.ClientServices
import app.baander.platform.PlatformServices
import app.baander.playback.Media3Player
import app.baander.playback.playableMusic
import app.baander.playback.video.FilmPicture
import app.baander.playback.video.playableVideo
import kotlinx.coroutines.launch
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject

/**
 * Shows the film that plays and calls the client core by the names of its README, to try films before the app has pages
 * for them. Every state it is told goes to the log:
 *
 * `adb shell am start -n app.baander/.diagnostics.FilmActivity --es name video.open --es with '{"videoId":"…"}'`
 *
 * Its sign-in is its own, apart from that of the app. It has a player and a client for each process, so that turning the
 * device is the same as in the app.
 */
class FilmActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        val films = films ?: Films(application as BaanderApplication).also { films = it }
        setContent { Shown(films) }
        if (savedInstanceState == null) call(intent)
    }

    override fun onNewIntent(intent: Intent) {
        super.onNewIntent(intent)
        call(intent)
    }

    private fun call(intent: Intent) {
        val name = intent.getStringExtra("name") ?: return
        val with = intent.getStringExtra("with") ?: "{}"
        lifecycleScope.launch {
            val answer = try {
                films?.client?.call<JsonElement, JsonObject>(name, Json.decodeFromString(with))
            } catch (failure: ClientFailure) {
                failure.message
            }
            // What a sign-in answers is nobody else's.
            Log.i(TAG, "$name ${if (name.startsWith("session.")) "done" else answer}")
        }
    }

    private companion object {
        var films: Films? = null
    }
}

private const val TAG = "BaanderFilm"

private class Films(app: BaanderApplication) {
    private val thread = HandlerThread("films").apply { start() }
    val player = Media3Player(app, thread.looper, app.http)
    private val base = PlatformServices(app, app.http, folder = "films")
    val client = BaanderClient(
        object : ClientServices by base {
            override val player = this@Films.player
            override val device = base.device.copy(music = playableMusic(), video = playableVideo(app).also { Log.i(TAG, "$it") })
        },
        thread.looper,
    )
}

@Composable
private fun Shown(films: Films) {
    var state by remember { mutableStateOf("") }
    LaunchedEffect(films) {
        launch { films.client.watch<JsonObject>("playback.position").collect { Log.i(TAG, "position $it") } }
        films.client.watch<JsonObject>("video").collect {
            state = "${it["state"]} ${it["error"]} ${it["notice"]}"
            Log.i(TAG, "video $it")
        }
    }
    Box(Modifier.fillMaxSize()) {
        FilmPicture(films.player.film, Modifier.fillMaxSize())
        BasicText(state, Modifier.safeDrawingPadding(), TextStyle(color = Color.White, fontSize = 12.sp))
    }
}
