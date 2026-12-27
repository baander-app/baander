package app.baander.playback.service

import android.app.Application
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.ServiceConnection
import android.os.IBinder
import androidx.media3.session.MediaSessionService
import kotlin.time.Duration
import kotlin.time.Duration.Companion.minutes
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.firstOrNull
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive

/** What the notification and the lock screen show. */
internal data class Shown(
    /** The music of this device; null for [Reason], or for nothing. */
    val music: Playback? = null,
    /** Why there is something to show without music. */
    val reason: Reason? = null,
    /** It plays or is about to. Android keeps the service in the foreground for nothing less, so it stays true through a call and an outage. */
    val wants: Boolean = false,
    /** It wants to play and makes no sound now. */
    val waits: Boolean = false,
) {
    enum class Reason {
        /** The app has just started and does not know its music yet. */
        STARTS,

        /** Playback moves to another device or comes from one. */
        MOVES,
    }

    val isNothing get() = music == null && reason == null
}

/** The application of a [PlaybackService], which has the client. */
interface PlaybackHost {
    val playback: PlaybackKeeper
}

/**
 * Does what Android expects of an app that plays while the client core plays here. It asks for the sound and gives way
 * to that of others, pauses when headphones are unplugged, keeps the device awake and has a [PlaybackService] in the
 * foreground. It tells the core what the core cannot see: whether the app is visible and what the connection costs.
 *
 * It decides from its own copy of the core's state, on the main thread, and lives as long as the client.
 */
class PlaybackKeeper(private val app: Application, private val core: PlaybackCore) : AutoCloseable {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private val focus = AudioFocus(app, ::followFocus)
    private val headphones = Headphones(app, ::pause)
    private val wakefulness = Wakefulness(app)

    private val playback = MutableStateFlow(Playback())
    private val devices = MutableStateFlow(Devices())
    private var isVisible = false

    /** Android has paused the music, for a call for example, and it goes on by itself. */
    private var isHeld = false

    /** The controls were taken away with the notification, until something plays again. */
    private var isPutAway = false

    /** A play from outside the app that the core does not have yet. */
    private var starting: Job? = null
    private var hasPlayed = false

    /** How often the service has come to the foreground. */
    private val foregrounds = MutableStateFlow(0)

    /** Runs while the app is hidden and playback moves between devices, for as long as that may keep the connection. */
    private var moving: Job? = null
    private var isMoveLate = false

    // As the core has it. It begins connected and with a picture.
    private var isConnected = true
    private var showsPicture = true
    private var lettingGo: Job? = null

    private val state = MutableStateFlow(Shown())
    internal val shown: StateFlow<Shown> get() = state
    internal val position: Flow<Position> get() = core.position
    internal val queue: Flow<Queue> get() = core.queue

    private val network = NetworkWatch(app) { isMetered -> tell("network.changed", "metered" to JsonPrimitive(isMetered)) }
    private val visibility = Visibility(app) { isVisible ->
        this.isVisible = isVisible
        update()
    }

    // The service

    private val connection = object : ServiceConnection {
        override fun onServiceConnected(name: ComponentName, service: IBinder) {}
        override fun onServiceDisconnected(name: ComponentName) {}
    }
    private var isBound = false

    init {
        scope.launch { core.playback.collect(::follow) }
        scope.launch {
            core.devices.collect {
                devices.value = it
                update()
            }
        }
        update()
    }

    /** Media3 starts the service itself once it wants to play. It is only bound here, which Android always allows. */
    private fun bind(wanted: Boolean) {
        if (isBound == wanted) return
        isBound = wanted
        if (wanted) {
            app.bindService(Intent(app, PlaybackService::class.java).setAction(MediaSessionService.SERVICE_INTERFACE), connection, Context.BIND_AUTO_CREATE)
        } else {
            app.unbindService(connection)
        }
    }

    private fun follow(now: Playback) {
        val before = playback.value
        playback.value = now
        if (!now.isHere) isHeld = false
        if (now.playsHere) {
            hasPlayed = true
            isPutAway = false
            if (!before.playsHere) askToBeHeard()
        }
        update()
    }

    // The sound of others

    private fun askToBeHeard() = when (focus.request()) {
        AudioFocus.Answer.GRANTED -> isHeld = false
        AudioFocus.Answer.LATER -> hold()
        AudioFocus.Answer.REFUSED -> pause()
    }

    private fun followFocus(change: AudioFocus.Change) {
        when (change) {
            AudioFocus.Change.GONE -> pause()
            AudioFocus.Change.GONE_FOR_A_WHILE -> if (playback.value.playsHere) hold()
            AudioFocus.Change.BACK -> if (isHeld) {
                // It is held until the core says that it plays, unless the news of its pause is not here yet.
                if (playback.value.playsHere) isHeld = false
                tell("playback.play")
            }
        }
    }

    private fun hold() {
        isHeld = true
        tell("playback.pause")
        update()
    }

    // What is asked for outside the app

    /** Pauses until somebody asks for the music again. */
    internal fun pause() {
        starting?.cancel()
        starting = null
        isHeld = false
        if (moving != null) isMoveLate = true
        if (playback.value.isHere) tell("playback.pause")
        update()
    }

    /** Pauses and takes the controls away. */
    internal fun putAway() {
        isPutAway = true
        pause()
    }

    /**
     * Plays once Android lets this app be heard, for which its service has to be in the foreground. In an app that has just
     * started it also waits for the place where the music stood, which comes over the connection. When that says that the
     * music has moved to another device, nothing plays: the person may be far from there.
     */
    internal fun play() {
        if (starting != null) return
        isPutAway = false
        val foregroundsBefore = foregrounds.value
        starting = scope.launch(Dispatchers.Main) {
            if (!isVisible) withTimeoutOrNull(FOREGROUND_LIMIT) { foregrounds.first { it > foregroundsBefore } }
            if (withTimeoutOrNull(START_LIMIT) { playback.first { it.kind.isNotEmpty() } } != null) {
                if (!hasPlayed) withTimeoutOrNull(PLACE_LIMIT) { devices.first { it.isRestored } }
                // Asked anew, because the news of the devices can come before that of the music.
                if (core.playback.firstOrNull()?.isHere == true) {
                    tell("playback.play")
                    withTimeoutOrNull(ANSWER_LIMIT) { playback.first { it.playsHere } }
                }
            }
            starting = null
            update()
        }
        update()
    }

    internal fun next() = tell("playback.next")
    internal fun previous() = tell("playback.previous")
    internal fun seek(seconds: Double) = tell("playback.seek", "position" to JsonPrimitive(seconds))
    internal fun playAt(index: Int) = tell("queue.playAt", "index" to JsonPrimitive(index))
    internal suspend fun picture(address: String): ByteArray = core.picture(address)

    /** The music that a card in Android's settings offers after a restart, or null. */
    internal suspend fun lastMusic(): Playback? =
        withTimeoutOrNull(START_LIMIT) { playback.first { it.kind.isNotEmpty() } }?.takeIf { it.isHere && !it.isVideo }

    /** The service is in the foreground. */
    internal fun cameToForeground() {
        foregrounds.value++
    }

    /** Android does not let the service into the foreground, so nobody would hear the music. */
    internal fun staysInBackground() = pause()

    // What follows from all of it

    private fun update() {
        val now = playback.value
        if (now.isVideo && !isVisible && (now.playsHere || isHeld)) {
            // A film goes on only where somebody sees it.
            isHeld = false
            if (now.playsHere) tell("playback.pause")
        }
        followMove()
        val isActive = now.playsHere || isHeld || starting != null
        if (!isActive) focus.abandon()
        headphones.isWatched = isActive
        showPicture(isVisible)
        connect(isVisible || isActive || isMoving)
        wakefulness.isHeld = isActive || !isVisible && (isConnected || lettingGo != null)
        state.value = show(now)
        bind(state.value.wants)
    }

    private val isMoving get() = moving != null && !isMoveLate

    private fun followMove() {
        if (isVisible || !devices.value.isMoving) {
            moving?.cancel()
            moving = null
            isMoveLate = false
        } else if (moving == null) {
            moving = scope.launch(Dispatchers.Main) {
                delay(MOVE_LIMIT)
                isMoveLate = true
                update()
            }
        }
    }

    private fun show(now: Playback): Shown {
        val music = now.takeIf { it.isHere && !it.isVideo && !isPutAway }
        val plays = music?.playsHere == true
        val wants = plays || (music != null && isHeld) || starting != null || isMoving
        val reason = if (starting != null) Shown.Reason.STARTS else Shown.Reason.MOVES.takeIf { isMoving }
        return Shown(music, reason.takeIf { music == null }, wants, waits = wants && (!plays || isHeld || now.waiting || now.reconnecting))
    }

    private fun showPicture(shown: Boolean) {
        if (showsPicture == shown) return
        showsPicture = shown
        tell("live.picture", "shown" to JsonPrimitive(shown))
    }

    /** It lets go of the connection a moment later, because one page follows another and a song the next. */
    private fun connect(wanted: Boolean) {
        if (wanted) {
            lettingGo?.cancel()
            lettingGo = null
            if (isConnected) return
            isConnected = true
            tell("live.resume")
        } else if (isConnected && lettingGo == null) {
            lettingGo = scope.launch(Dispatchers.Main) {
                delay(LETS_GO_AFTER)
                isConnected = false
                core.perform("live.pause")
                lettingGo = null
                update()
            }
        }
    }

    private fun tell(name: String, vararg parameters: Pair<String, JsonPrimitive>) {
        scope.launch { core.perform(name, JsonObject(parameters.toMap())) }
    }

    /** Ends it before the client. */
    override fun close() {
        scope.cancel()
        network.close()
        visibility.close()
        focus.abandon()
        headphones.isWatched = false
        wakefulness.isHeld = false
        state.value = Shown()
        bind(false)
    }

    private companion object {
        /** Playback that moves waits for a person at the other device for this long. */
        val MOVE_LIMIT: Duration = 3.minutes
        val LETS_GO_AFTER: Duration = 1.seconds
        val FOREGROUND_LIMIT: Duration = 2.seconds
        val START_LIMIT: Duration = 5.seconds
        val PLACE_LIMIT: Duration = 10.seconds
        val ANSWER_LIMIT: Duration = 1.seconds
    }
}
