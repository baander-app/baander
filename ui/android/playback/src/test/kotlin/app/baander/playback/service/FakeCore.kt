package app.baander.playback.service

import android.app.Application
import android.content.ComponentName
import android.content.Intent
import android.media.AudioManager
import android.os.Binder
import android.os.Looper
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.emitAll
import kotlinx.coroutines.flow.emptyFlow
import kotlinx.coroutines.flow.flow
import kotlinx.serialization.json.JsonObject
import org.robolectric.Shadows.shadowOf
import org.robolectric.util.ReflectionHelpers

/** A client core whose states the test sets. It pauses and plays when it is told to. */
internal class FakeCore : PlaybackCore {
    override val playback = MutableStateFlow(Playback())

    /** Where the music stands, in seconds. A watch begins with it and then hears of [moveTo]. */
    var place = 0.0
    private val moves = MutableSharedFlow<Position>(extraBufferCapacity = 1)
    override val position = flow {
        emit(Position(place))
        emitAll(moves)
    }

    override val queue = MutableStateFlow(Queue())
    override val devices = MutableStateFlow(Devices(connected = true))

    /** While it is there, the core has not carried out the `live.pause` that it was told. */
    var pausing: CompletableDeferred<Unit>? = null

    /** What it was told, as `playback.seek position=3.0`. */
    val told = mutableListOf<String>()

    override suspend fun perform(name: String, parameters: JsonObject) {
        told += listOf(name).plus(parameters.map { (key, value) -> "$key=$value" }).joinToString(" ")
        val now = playback.value
        when (name) {
            "playback.pause" -> playback.value = now.copy(playing = false)
            "live.pause" -> pausing?.await()
            "playback.play" -> if (now.kind.isNotEmpty()) playback.value = now.copy(playing = true)
        }
    }

    fun moveTo(seconds: Double) {
        place = seconds
        moves.tryEmit(Position(seconds))
    }

    override suspend fun picture(address: String, pixels: Int): ByteArray = error("There is no picture at $address.")

    /** The last word it was told of these names. */
    fun last(vararg names: String) = told.lastOrNull { line -> names.any(line::startsWith) }
    fun count(name: String) = told.count { it.startsWith(name) }
}

internal fun song(id: String = "song-1", playing: Boolean = true) = Playback(
    kind = "song", id = id, title = "The $id", subtitle = "Anna Sørensen", album = "Gold", artworkUrl = "/api/albums/gold/cover",
    playing = playing, duration = 200.0, canSkip = true, canSeek = true,
)

internal class TestApplication : Application(), PlaybackHost {
    val core = FakeCore()

    /** The client of a household knows no other devices. */
    var isHousehold = false

    /** What the app sends to itself gets lost. */
    var isDeaf = false

    override fun sendBroadcast(intent: Intent) {
        if (!isDeaf || intent.`package` != packageName) super.sendBroadcast(intent)
    }

    override val playback by lazy {
        PlaybackKeeper(this, if (isHousehold) object : PlaybackCore by core { override val devices = emptyFlow<Devices>() } else core)
    }

    override fun onCreate() {
        super.onCreate()
        shadowOf(this).setComponentNameAndServiceForBindService(ComponentName(this, PlaybackService::class.java), Binder())
    }
}

/** Lets the time of the main thread pass. */
internal fun pass(seconds: Double = 0.0) = shadowOf(Looper.getMainLooper()).idleFor((seconds * 1000).toLong(), TimeUnit.MILLISECONDS)

/** Another app takes the sound, or gives it back. */
internal fun Application.report(focusChange: Int) {
    val request = checkNotNull(shadowOf(getSystemService(AudioManager::class.java)).lastAudioFocusRequest).audioFocusRequest
    // Android hides the way to the listener.
    ReflectionHelpers.callInstanceMethod<AudioManager.OnAudioFocusChangeListener>(request, "getOnAudioFocusChangeListener").onAudioFocusChange(focusChange)
    pass()
}
