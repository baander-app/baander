package app.baander.playback.service

import android.util.Log
import app.baander.client.BaanderClient
import app.baander.client.ClientFailure
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.catch
import kotlinx.coroutines.flow.conflate
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

/** The client core as the playback service uses it, by the names in the README of packages/baander-client-core. A test answers in its place. */
interface PlaybackCore {
    val playback: Flow<Playback>
    val position: Flow<Position>
    val queue: Flow<Queue>

    /** The client of a household has none. */
    val devices: Flow<Devices>

    /** Operations reach the core in the order of these calls. One that fails is in the log. */
    suspend fun perform(name: String, parameters: JsonObject = JsonObject(emptyMap()))

    /** The smallest picture of the server that is at least so many [pixels] wide. It throws a [ClientFailure]. */
    suspend fun picture(address: String, pixels: Int): ByteArray
}

/** The state `playback`: what plays on this device, or with [remote] on another one. */
@Serializable
data class Playback(
    val kind: String = "",
    val id: String = "",
    val title: String = "",
    val subtitle: String = "",
    val album: String = "",
    val artworkUrl: String = "",
    val remote: Boolean = false,
    val live: Boolean = false,
    val playing: Boolean = false,
    val waiting: Boolean = false,
    val reconnecting: Boolean = false,
    /** Why it stopped, which songs were skipped, or that this one plays above the quality limit. */
    val message: String = "",
    val volume: Double = 1.0,
    val duration: Double = 0.0,
    val canSkip: Boolean = false,
    val canSeek: Boolean = false,
) {
    val isHere get() = kind.isNotEmpty() && !remote
    val playsHere get() = isHere && playing
    val isSong get() = kind == "song"
    val isStation get() = kind == "station"
    val isVideo get() = kind == "video"
}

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
data class Devices(val connected: Boolean = false, val transfer: String = "", val busy: Boolean = false, val recovery: String = "") {
    /** Playback is on its way from one device to another. */
    val isMoving get() = busy || transfer.isNotEmpty()

    /** The position where the music stood when the app last ended has arrived, or there is none. */
    val isRestored get() = connected && recovery.isEmpty() && transfer.isEmpty()
}

class ClientPlaybackCore(private val client: BaanderClient) : PlaybackCore {
    override val playback = client.watch<Playback>("playback").newest()
    override val position = client.watch<Position>("playback.position").newest()
    override val queue = client.watch<Queue>("queue").newest()
    override val devices = client.watch<Devices>("playback.devices").newest()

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
    private data class Picture(val address: String, val pixels: Int)
}
