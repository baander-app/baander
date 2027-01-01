package app.baander.playback.service

import android.app.Application
import android.content.ComponentName
import android.content.Context
import android.content.Intent
import android.content.ServiceConnection
import android.os.IBinder
import android.os.SystemClock
import androidx.media3.session.MediaSessionService
import app.baander.playback.video.FilmOutputs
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
import kotlinx.coroutines.flow.combine
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.firstOrNull
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.encodeToJsonElement

/** What the notification and the lock screen show. */
internal data class Shown(
    /** The music of this device, or its book or episode; null for [Reason], or for nothing. */
    val music: Playback? = null,
    /** When the core said so, in the time of [SystemClock.elapsedRealtime]. The music stood at its position then. */
    val toldAt: Long = 0,
    /** Why there is something to show without music. */
    val reason: Reason? = null,
    /** It plays or is about to. Android keeps the service in the foreground for nothing less, so it stays true through a call and an outage. */
    val wants: Boolean = false,
    /** It wants to play and makes no sound now. */
    val waits: Boolean = false,
    /** The [music] is an episode whose file the server gets first. */
    val getting: Getting? = null,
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
 * A film pauses when nobody sees it any more. A TV that is switched off ends everything.
 *
 * It decides from its own copy of the core's state, on the main thread, and lives as long as the client.
 */
class PlaybackKeeper(private val app: Application, private val core: PlaybackCore) : AutoCloseable {
    private val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
    private val focus = AudioFocus(app, ::followFocus)
    private val headphones = Headphones(app, ::pause)
    private val wakefulness = Wakefulness(app)

    private val playback = MutableStateFlow(Playback())
    private var toldAt = 0L
    private val devices = MutableStateFlow(Devices())
    private var getting: Getting? = null
    private var isVisible = false

    /** The TV is switched off. */
    private var isAsleep = false

    /** What has happened to the TV while nobody saw the app is still on its way. */
    private var isBehind = false
    private var catchingUp: Job? = null
    private val upToDate = MutableStateFlow(true)

    /**
     * Whether the core knows if the TV was switched off, and has decided who has it now. It is false while nobody sees the
     * app and for a moment afterwards. Until then a page can be that of a member who has the TV no more.
     */
    val isUpToDate: StateFlow<Boolean> get() = upToDate

    /** Android has paused the music, for a call for example, and it goes on by itself. */
    private var isHeld = false

    /** The controls were taken away with the notification, until something plays again. */
    private var isPutAway = false

    /** A play from outside the app that the core does not have yet. */
    private var starting: Job? = null
    private var hasPlayed = false

    /** Before the app ended a book or an episode played last. */
    private var wasSpokenLast = false

    /** One has been here since the app began, so that the queue is there because somebody went back to it. */
    private var hasHadSpoken = false

    /** This is the queue of songs, which is not what the person means with a play button outside the app. */
    private fun isOldQueue(now: Playback) = wasSpokenLast && !hasHadSpoken && !hasPlayed && !now.isSpoken

    /** What there is to play here. The core is asked anew, because the news of the devices can come before that of the music. */
    private suspend fun whatIsHere(): Playback? = core.playback.firstOrNull()?.takeIf { it.isHere && !isOldQueue(it) }

    /** Android asks what was played last. */
    private var isAsked = false

    /** How often the service has come to the foreground. */
    private val foregrounds = MutableStateFlow(0)

    /** Something keeps the connection of the hidden app, but for no longer than the [limit]. */
    private inner class AtMost(private val limit: Duration) {
        private var time: Job? = null
        private var isOver = false
        val isRunning get() = time != null && !isOver

        fun follow(holds: Boolean) {
            if (!holds) {
                time?.cancel()
                time = null
                isOver = false
            } else if (time == null) {
                time = scope.launch(Dispatchers.Main) {
                    delay(limit)
                    end()
                    update()
                }
            }
        }

        fun end() {
            isOver = time != null
        }
    }

    /** Playback moves between devices. */
    private val moving = AtMost(MOVE_LIMIT)

    /** The music of a TV is paused, which its core forgets with the connection. Android's play button would do nothing then. */
    private val resting = AtMost(REST_LIMIT)

    // As the core has it. It begins connected and with a picture.
    private var isConnected = true
    private var showsPicture = true
    private var lettingGo: Job? = null

    /** That is because the TV was switched off. */
    private var isStandby = false

    private val state = MutableStateFlow(Shown())
    internal val shown: StateFlow<Shown> get() = state
    internal val queue: Flow<Queue> get() = core.queue

    /** The one of a phone goes off in a pocket, where the music goes on. */
    private val screen = if (app.isTelevision) Screen(app, ::followScreen) else null

    /** Somebody changes the screen or the receiver of a TV, and seldom those of a phone. */
    private val outputs = if (app.isTelevision) FilmOutputs(app) { video -> tell("device.changed", "video" to describing.encodeToJsonElement(video)) } else null
    private val network = NetworkWatch(app) { isMetered -> tell("network.changed", "metered" to JsonPrimitive(isMetered)) }
    private val visibility = Visibility(app) { isVisible ->
        this.isVisible = isVisible
        if (screen != null) catchUp(screen)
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
            core.getting.collect {
                getting = it
                update()
            }
        }
        scope.launch {
            core.devices.collect {
                devices.value = it
                if (it.awaitsSpoken) wasSpokenLast = true
                update()
            }
            // A household has no other devices, and so no music that could have moved to one.
            devices.value = Devices(connected = true)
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
        toldAt = SystemClock.elapsedRealtime()
        if (!now.isHere) isHeld = false
        if (now.isSpoken && now.isHere) hasHadSpoken = true
        if (now.playsHere) {
            hasPlayed = true
            isPutAway = false
            if (!before.playsHere || now.isSpoken != before.isSpoken) askToBeHeard()
        }
        update()
    }

    // The sound of others

    private fun askToBeHeard() = when (focus.request(playback.value.isSpoken)) {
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
        moving.end()
        if (playback.value.isHere) tell("playback.pause")
        update()
    }

    /** Pauses and takes the controls away. It also ends the wait for the file of an episode, which goes on through a pause. */
    internal fun putAway() {
        val isGetting = state.value.getting != null
        isPutAway = true
        pause()
        if (isGetting) tell("spoken.stopGetting")
    }

    /**
     * Plays once Android lets this app be heard, for which its service has to be in the foreground. In an app that has just
     * started it also waits for the [place], and for a book or an episode as long as the core waits with music for the
     * network. When the music has moved to another device or the book does not come, nothing plays: the person may be far
     * from that device, and has not asked for the songs of before.
     */
    internal fun play() = start("playback.play")

    private fun start(name: String, vararg parameters: Pair<String, JsonElement>) {
        if (starting != null || isAsleep) return
        isPutAway = false
        val foregroundsBefore = foregrounds.value
        starting = scope.launch(Dispatchers.Main) {
            if (!isVisible) withTimeoutOrNull(FOREGROUND_LIMIT) { foregrounds.first { it > foregroundsBefore } }
            place()
            if (devices.value.awaitsSpoken) withTimeoutOrNull(SPOKEN_LIMIT) { isThere.first { it } }
            if (whatIsHere() != null) {
                tell(name, *parameters)
                withTimeoutOrNull(ANSWER_LIMIT) { playback.first { it.playsHere } }
            }
            starting = null
            update()
        }
        update()
    }

    /**
     * Waits until the core has what this device played last. The queue names a song at once. Its place comes over the
     * connection, and so does a book or an episode at all.
     */
    private suspend fun place() {
        withTimeoutOrNull(PLACE_LIMIT) { isThere.first { it } }
    }

    private val isThere = combine(playback, devices) { now, devices ->
        now.kind.isNotEmpty() && (hasPlayed || devices.isRestored) || wasSpokenLast && devices.isSettled
    }

    internal fun next() = skip("playback.next")
    internal fun previous() = skip("playback.previous")
    internal fun skipBack() = tell("spoken.skipBack")
    internal fun skipForward() = tell("spoken.skipForward")

    /** Goes to a place in what is shown, which of a book is the chapter. */
    internal fun seek(seconds: Double) = tell("playback.seekControls", "position" to JsonPrimitive(seconds))
    internal fun setRate(rate: Double) = tell("spoken.setRate", "rate" to JsonPrimitive(rate))
    internal fun playAt(index: Int) = skip("queue.playAt", "index" to JsonPrimitive(index))

    /** In the core another song also begins to play, so without music that plays it waits as [play] does. Another chapter stays paused. */
    private fun skip(name: String, vararg parameters: Pair<String, JsonElement>) {
        val begun = starting
        when {
            begun != null -> scope.launch {
                begun.join()
                // The play has perhaps found the music on another device.
                if (!begun.isCancelled) skip(name, *parameters)
            }
            isVisible || isHeld || playback.value.playsHere || playback.value.isSpoken -> tell(name, *parameters)
            else -> start(name, *parameters)
        }
    }

    internal suspend fun picture(address: String, pixels: Int): ByteArray = core.picture(address, pixels)

    /** The music, the book or the episode that a card in Android's settings offers after a restart, or null. */
    internal suspend fun lastMusic(): Playback? {
        isAsked = true
        update()
        try {
            place()
        } finally {
            isAsked = false
            update()
        }
        return whatIsHere()?.takeUnless(Playback::isVideo)
    }

    /** The service is in the foreground. */
    internal fun cameToForeground() {
        foregrounds.value++
    }

    /** Android does not let the service into the foreground, so nobody would hear the music. */
    internal fun staysInBackground() = pause()

    // What follows from all of it

    private fun update() {
        if (playback.value.isVideo && !isVisible && (playback.value.playsHere || isHeld)) {
            // A film goes on only where somebody sees it.
            isHeld = false
            if (playback.value.playsHere) tell("playback.pause")
        }
        val now = playback.value
        val isActive = !isAsleep && (now.playsHere || isHeld || starting != null)
        val isMusicPaused = now.isHere && !now.isVideo && !isActive && !isPutAway
        moving.follow(!isVisible && devices.value.isMoving)
        resting.follow(app.isTelevision && !isVisible && !isAsleep && isMusicPaused)
        if (!isActive) focus.abandon()
        headphones.isWatched = isActive
        showPicture(isVisible)
        // A TV that was off meanwhile has perhaps nobody any more for whom it could connect.
        connect(!isAsleep && (isVisible && !isBehind || isActive || isAsked || moving.isRunning || resting.isRunning))
        wakefulness.isHeld = isActive || (isAsleep || !isVisible) && (isConnected || lettingGo != null)
        state.value = show(now)
        bind(state.value.wants)
        upToDate.value = !isBehind && !isStandby
    }

    private fun show(now: Playback): Shown {
        if (isAsleep) return Shown()
        val music = now.takeIf { it.isHere && !it.isVideo && !isPutAway && !isOldQueue(it) }
        val plays = music?.playsHere == true
        val wants = plays || (music != null && isHeld) || starting != null || moving.isRunning
        val reason = if (starting != null) Shown.Reason.STARTS else Shown.Reason.MOVES.takeIf { moving.isRunning }
        val waits = wants && (!plays || isHeld || now.waiting || now.reconnecting || now.preparing)
        return Shown(music, if (music == null) 0 else toldAt, reason.takeIf { music == null }, wants, waits, getting?.takeIf { it.item == music?.id })
    }

    private fun showPicture(shown: Boolean) {
        if (showsPicture == shown) return
        showsPicture = shown
        tell("live.picture", "shown" to JsonPrimitive(shown))
    }

    /** It lets go of the connection a moment later, because one page follows another and a song the next. */
    private fun connect(wanted: Boolean) {
        if (wanted) {
            // Nothing keeps standby from the core. The connection comes after it.
            if (isStandby) return
            lettingGo?.cancel()
            lettingGo = null
            if (isConnected) return
            isConnected = true
            tell("live.resume")
        } else if (isConnected && lettingGo == null) {
            letGo()
        }
    }

    private fun letGo() {
        lettingGo?.cancel()
        lettingGo = scope.launch(Dispatchers.Main) {
            if (!isStandby) delay(LETS_GO_AFTER)
            isConnected = false
            core.perform("live.pause", if (isStandby) JsonObject(mapOf("standby" to JsonPrimitive(true))) else JsonObject(emptyMap()))
            lettingGo = null
            isStandby = false
            update()
        }
    }

    /** Whoever hears that the screen goes on, and not that it went off before, was frozen meanwhile. */
    private fun followScreen(isOn: Boolean) {
        if (!isOn || !isAsleep) switchOff()
        isAsleep = !isOn
        update()
    }

    /** A TV that is switched off ends what plays, and the core decides who has it afterwards, also when the app was hidden before. */
    private fun switchOff() {
        starting?.cancel()
        starting = null
        isHeld = false
        isStandby = true
        letGo()
    }

    /** Without an answer of Android nobody knows whether the TV was off, and a member with a PIN has to be safe. */
    private fun catchUp(screen: Screen) {
        isBehind = true
        catchingUp?.cancel()
        if (!isVisible) return
        catchingUp = scope.launch {
            if (withTimeoutOrNull(NEWS_LIMIT) { screen.catchUp() } == null) switchOff()
            isBehind = false
            update()
        }
    }

    private fun tell(name: String, vararg parameters: Pair<String, JsonElement>) {
        scope.launch { core.perform(name, JsonObject(parameters.toMap())) }
    }

    /** Ends it before the client. */
    override fun close() {
        scope.cancel()
        screen?.close()
        outputs?.close()
        network.close()
        visibility.close()
        focus.abandon()
        headphones.isWatched = false
        wakefulness.isHeld = false
        state.value = Shown()
        bind(false)
    }

    private companion object {
        val describing = Json { explicitNulls = false }

        /** Playback that moves waits for a person at the other device for this long. */
        val MOVE_LIMIT: Duration = 3.minutes

        /** As long as Media3 keeps a service in the foreground whose player is paused. */
        val REST_LIMIT: Duration = 10.minutes
        val LETS_GO_AFTER: Duration = 1.seconds

        /** It takes Android a few milliseconds, and longer on a TV that has just started. */
        val NEWS_LIMIT: Duration = 5.seconds
        val FOREGROUND_LIMIT: Duration = 2.seconds
        val PLACE_LIMIT: Duration = 10.seconds

        /** As long as the core lets music that plays wait for the network. */
        val SPOKEN_LIMIT: Duration = 10.minutes
        val ANSWER_LIMIT: Duration = 5.seconds
    }
}
