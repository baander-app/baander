package app.baander.playing

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.Shown
import app.baander.core.call
import app.baander.core.failing
import app.baander.core.perform
import app.baander.core.shown
import app.baander.core.watch
import app.baander.playback.service.Playback
import app.baander.playback.service.Position
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.launch
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds
import kotlin.time.DurationUnit

/** A device of the person that is connected to the server and can play. */
@Serializable
data class Device(
    val id: String,
    val name: String = "",
    val kind: String = "",
    /** It is this one. */
    val local: Boolean = false,
    /** It has the account's playback. */
    val active: Boolean = false,
    /** It can play what plays now. */
    val compatible: Boolean = true,
    /** What it can play at all: `song`, `video` and `spoken`. */
    val plays: List<String> = emptyList(),
)

/** The state `playback.devices`: where playback can move to, and what became of a move. */
@Serializable
data class Devices(
    val connected: Boolean = false,
    val devices: List<Device> = emptyList(),
    val activeName: String = "",
    val transfer: String = "",
    val unconfirmed: Boolean = false,
    val overridable: Boolean = false,
    val resumable: Boolean = false,
    val busy: Boolean = false,
    val message: String = "",
    /** How many requests have failed. The next one can have the same [message]. */
    val failures: Int = 0,
    val recovery: String = "",
    val recoveryRetryable: Boolean = false,
) {
    /** The devices for something of this [kind], or none when only this one can play it. */
    fun choicesFor(kind: String) = devices.filter { kind in it.plays }.takeUnless { it.all(Device::local) }.orEmpty()

    /** The device that playback was moved to has not said whether it plays. */
    val isUncertain get() = transfer == "uncertain"

    /** What this device played before a restart has arrived, or there is nothing. */
    val isRestored get() = connected && recovery.isEmpty() && transfer.isEmpty()

    /** Playback is not on its way already, and no device has yet to say that it has stopped. */
    val mayMove get() = connected && transfer.isEmpty() && !unconfirmed
}

/** The state `queue`: the music that plays and follows. The songs go back to the core as they came. */
@Serializable
data class Queue(
    val tracks: List<Item> = emptyList(),
    val index: Int = 0,
    /** Of the album or the list that the songs are from. */
    val name: String = "",
    val shuffled: Boolean = false,
    val repeat: String = "off",
) {
    fun moved(from: Int, to: Int): Queue {
        val order = tracks.indices.toMutableList().apply { add(to, removeAt(from)) }
        return copy(tracks = order.map(tracks::get), index = order.indexOf(index))
    }
}

/**
 * Something to play for which a person chooses the device: a `song`, a `video` or something `spoken`, by its [kind].
 * [parameters] reads what the core takes besides the device.
 */
class Start(val title: String, val kind: String, val parameters: suspend () -> JsonObject) {
    val operation get() = if (kind == "spoken") "spoken.startOn" else "playback.startOn"
}

/**
 * What plays, here or on another device of the person, and what they can do with it. It is nothing while the app has no
 * player, because the core does not know the names of playing then.
 */
@Stable
class Playing(private val core: ClientCore, private val news: News) {
    var playback by mutableStateOf(Playback())
        private set
    var position by mutableStateOf(Duration.ZERO)
        private set
    var devices by mutableStateOf(Devices())
        private set
    var queue by mutableStateOf(Queue())
        private set
    var spoken by mutableStateOf(Spoken())
        private set

    /** Whether the core has said what plays. What it says first is no news: it can be long ago. */
    var isKnown by mutableStateOf(false)
        private set

    /** How many requests had failed when the core last told of the devices. */
    private var failures: Int? = null

    /** The device that this one has sent something to, until it plays or refuses. A TV can ask its people first. */
    var asked by mutableStateOf<Device?>(null)
        private set

    /** What a person starts on another device, while they choose which one. */
    var start by mutableStateOf<Start?>(null)

    /** A press of a volume key that has changed the volume of another device, with that volume from 0 to 1. */
    class VolumeChange(val volume: Double)

    var volumeChange by mutableStateOf<VolumeChange?>(null)

    val isAnything get() = playback.kind.isNotEmpty()
    private var wasAnything = false

    /** Nothing plays, and nothing is on its way: after a restart a book or an episode comes only with the connection. */
    val isNothing get() = isKnown && !isAnything && (wasAnything || devices.isRestored)
    val isFilmHere get() = playback.isVideo && !playback.remote

    /** Something stands beside what plays: the queue and the lyrics of music, or the chapters of a book. */
    val hasList get() = !playback.isVideo && !(playback.isSpoken && spoken.chapters.isEmpty())

    /**
     * The episode that plays once the server has its file, or whose file did not come. Until then it is what plays, unless
     * something else goes on, such as a party.
     */
    val getting get() = spoken.getting?.takeIf { isCurrent("spoken", it.item) }

    /** Another device plays, and it hears this one. */
    val isElsewhere get() = playback.remote && devices.connected && !devices.unconfirmed

    fun isSong(id: String) = isCurrent("song", id)
    fun isStation(id: String) = isCurrent("station", "radio:$id")

    /** Whether the player has this book or episode open. */
    fun isOpen(item: Item) = isCurrent("spoken", item.id)

    private fun isCurrent(kind: String, id: String) = playback.kind == kind && playback.id == id

    /** Tells also why songs were skipped, that one plays above the quality limit, and why a device has refused. */
    suspend fun follow() = coroutineScope {
        launch {
            core.watch<Playback>("playback").failing { Playback() }.collect {
                // The player says itself why an episode does not come, for as long as it has that open.
                if (isKnown && it.message != playback.message && !it.isAwaited) news.tell(it.message)
                if (it.kind.isNotEmpty()) wasAnything = true
                playback = it
                isKnown = true
            }
        }
        launch { core.watch<Position>("playback.position").failing { Position() }.collect { position = it.position.seconds } }
        launch { core.watch<Queue>("queue").failing { Queue() }.collect { queue = it } }
        launch { core.watch<Spoken>("spoken").failing { Spoken() }.collect { spoken = it } }
        launch { core.watch<Devices>("playback.devices").failing { Devices() }.collect(::show) }
    }

    private fun show(next: Devices) {
        if (failures != null && next.failures != failures) {
            news.tell(next.message, isError = true, R.string.play_here_anyway, (::playHereAnyway).takeIf { next.overridable })
        }
        if (!next.busy) asked = null
        failures = next.failures
        devices = next
    }

    fun toggle() = wish("playback.toggle")
    fun next() = wish("playback.next")
    fun previous() = wish("playback.previous")
    fun toggleShuffle() = wish("queue.toggleShuffle")
    fun toggleRepeat() = wish("queue.toggleRepeat")
    fun playAt(index: Int) = wish("queue.playAt", "index" to index)
    fun remove(index: Int) = wish("queue.remove", "index" to index)

    fun skipBack() = wish("spoken.skipBack")
    fun skipForward() = wish("spoken.skipForward")
    fun playChapter(index: Int) = wish("spoken.playChapter", "chapter" to index)
    fun setRate(rate: Double) = wish("spoken.setRate", "rate" to rate)
    fun sleepAfter(minutes: Int) = wish("spoken.sleepAfter", "minutes" to minutes)
    fun sleepAtChapterEnd() = wish("spoken.sleepAtChapterEnd")
    fun stayAwake() = wish("spoken.stayAwake")

    /** Asks once more for the file of an episode that did not come. */
    fun tryAgain() = wish("podcasts.tryAgain")

    /** Ends the wait for the file, or puts away that it did not come. What played before stands paused. */
    fun stopGetting() = wish("spoken.stopGetting")

    /** Closes the book or the episode for the queue of songs, which stands paused where it was. */
    fun returnToMusic() = wish("spoken.returnToMusic")

    fun seek(place: Duration) {
        position = place
        wish("playback.seek", "position" to place.toDouble(DurationUnit.SECONDS))
    }

    /** Shows the new order at once, before the core has it from another device. */
    fun move(from: Int, to: Int) {
        queue = queue.moved(from, to)
        news.work {
            try {
                core.perform("queue.move", "from" to from, "to" to to)
            } catch (failure: ClientFailure) {
                queue = core.call("queue")
                throw failure
            }
        }
    }

    /** Changes the volume of the other device that plays. False when there is none, and the volume is this device's own. */
    fun changeVolume(by: Double): Boolean {
        if (!isElsewhere) return false
        val volume = (playback.volume + by).coerceIn(0.0, 1.0)
        playback = playback.copy(volume = volume)
        volumeChange = VolumeChange(volume)
        wish("playback.setVolume", "volume" to volume)
        return true
    }

    /** The lyrics of a song, with the time of each line when they are known. */
    fun lyricsOf(song: String): Shown = core.shown("lyrics.song", "publicId" to song)

    fun moveTo(device: Device) = news.work { ask(device, "playback.moveTo", JsonObject(emptyMap())) }

    /** Starts something on [device]. It never plays here on the way, and with this device it plays here. */
    fun startOn(device: Device, start: Start) = news.work {
        val title = start.parameters()
        news.tell(Item(title).text("notice"))
        ask(device, start.operation, title)
    }

    private suspend fun ask(device: Device, name: String, parameters: JsonObject) {
        core.perform(name, JsonObject(parameters + ("device" to JsonPrimitive(device.id))))
        show(core.call("playback.devices"))
        asked = device.takeIf { devices.busy && !it.local }
    }

    fun playHere() = wish("playback.playHere")

    /** Ends the hold of a device that is gone. What the person wanted to play before starts here then. */
    fun playHereAnyway() {
        wish("playback.playHereAnyway")
    }

    /** Asks whether the device has stopped. */
    fun checkDevice() = wish("playback.checkDevice")
    fun retryRecovery() = wish("playback.retryRecovery")

    private fun wish(name: String, vararg parameters: Pair<String, Any?>) = news.work { core.perform(name, *parameters) }
}
