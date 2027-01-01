package app.baander.playback.service

import android.util.Log
import app.baander.client.BaanderClient
import app.baander.client.ClientFailure
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.catch
import kotlinx.coroutines.flow.conflate
import kotlinx.coroutines.flow.map
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

/** The client core as the playback service uses it, by the names in the README of packages/baander-client-core. A test answers in its place. */
interface PlaybackCore {
    /** As Android's controls show it. It is there again after each jump, with the new [Playback.position]. */
    val playback: Flow<Playback>
    val queue: Flow<Queue>

    /** The client of a household has none. */
    val devices: Flow<Devices>

    /** Null while nothing waits for a file. The client of a household plays no episodes. */
    val getting: Flow<Getting?>

    /** Operations reach the core in the order of these calls. One that fails is in the log. */
    suspend fun perform(name: String, parameters: JsonObject = JsonObject(emptyMap()))

    /** The smallest picture of the server that is at least so many [pixels] wide. It throws a [ClientFailure]. */
    suspend fun picture(address: String, pixels: Int): ByteArray
}

/**
 * The states `playback` and `playback.controls`: what plays on this device, or with [remote] on another one. In the second
 * the chapter of a book is what plays, with the book as its [album], and only that one has the [position].
 */
@Serializable
data class Playback(
    val kind: String = "",
    /** With the kind `spoken`: a podcast episode, and not a book. */
    val episode: Boolean = false,
    val id: String = "",
    val title: String = "",
    val subtitle: String = "",
    val album: String = "",
    /** The chapter of a book or an episode that plays, empty without chapters. Then the item is its one chapter. */
    val chapter: String = "",
    val chapterIndex: Int = 0,
    val chapterStart: Double = 0.0,
    val chapterLength: Double = 0.0,
    val artworkUrl: String = "",
    val remote: Boolean = false,
    val live: Boolean = false,
    val playing: Boolean = false,
    val waiting: Boolean = false,
    val reconnecting: Boolean = false,
    /** The server copies or converts it before it can play. */
    val preparing: Boolean = false,
    /** Why it stopped, which songs were skipped, or that this one plays above the quality limit. */
    val message: String = "",
    val volume: Double = 1.0,
    val duration: Double = 0.0,
    /** How fast it plays. Only a book or an episode has another one than 1. */
    val rate: Double = 1.0,
    val position: Double = 0.0,
    val canSkip: Boolean = false,
    val canSeek: Boolean = false,
) {
    val isHere get() = kind.isNotEmpty() && !remote
    val playsHere get() = isHere && playing
    val isSong get() = kind == "song"
    val isStation get() = kind == "station"
    val isVideo get() = kind == "video"

    /** A book or an episode. */
    val isSpoken get() = kind == "spoken"

    /** An episode whose file the server has yet to get, or did not get. Every other one has a length. */
    val isAwaited get() = episode && duration == 0.0
}

/** The member `getting` of the state `spoken`: how far the server is with the file of the episode [item], which plays once it is there. */
@Serializable
data class Getting(
    val item: String = "",
    val failed: Boolean = false,
    /** What a screen reader says: that the file is on its way, or why it does not come. */
    val message: String = "",
    /** The same with the percentage. */
    val text: String = "",
)

/** The state `playback.position`, in seconds. */
@Serializable
data class Position(val position: Double = 0.0)

/** The state `queue`: the music that plays and follows. */
@Serializable
data class Queue(val tracks: List<Track> = emptyList(), val index: Int = 0) {
    @Serializable
    data class Track(val publicId: String = "", val title: String = "", val artistName: String? = null, val albumName: String? = null)
}

/** The state `playback.devices`, as far as it tells of a move between devices and of this one's place among them. */
@Serializable
data class Devices(
    val connected: Boolean = false,
    val transfer: String = "",
    val busy: Boolean = false,
    val recovery: String = "",
    /** The core has asked in vain for what played before the app ended, and asks no more by itself. */
    val recoveryRetryable: Boolean = false,
    /** A book or an episode was here before the app ended and has yet to come back. */
    val awaitsSpoken: Boolean = false,
) {
    /** Playback is on its way from one device to another. */
    val isMoving get() = busy || transfer.isNotEmpty()

    /** The position where the music stood when the app last ended has arrived, or there is none. */
    val isRestored get() = connected && recovery.isEmpty() && transfer.isEmpty() && !awaitsSpoken

    /** Nothing of before is on its way any more, whether it has arrived or nobody could say what it was. */
    val isSettled get() = !awaitsSpoken && transfer.isEmpty() && (connected || recoveryRetryable)
}

class ClientPlaybackCore(private val client: BaanderClient) : PlaybackCore {
    override val playback = client.watch<Playback>("playback.controls").newest()
    override val queue = client.watch<Queue>("queue").newest()
    override val devices = client.watch<Devices>("playback.devices").newest()
    override val getting = client.watch<Spoken>("spoken").newest().map { it.getting }

    /** Until the client ends, and nothing of a state that this client does not have. */
    private fun <Value> Flow<Value>.newest(): Flow<Value> = conflate().catch { if (it !is ClientFailure) throw it }

    override suspend fun perform(name: String, parameters: JsonObject) = try {
        client.perform(name, parameters)
    } catch (failure: ClientFailure) {
        Log.w("Playback", "$name: ${failure.message}")
        Unit
    }

    override suspend fun picture(address: String, pixels: Int): ByteArray = client.bytes("library.image", Picture(address, pixels)).data

    @Serializable
    private data class Spoken(val getting: Getting? = null)

    @Serializable
    private data class Picture(val address: String, val pixels: Int)
}
