package app.baander.client

import android.os.SystemClock
import kotlinx.serialization.SerialName
import kotlinx.serialization.Serializable
import java.security.SecureRandom
import kotlin.time.Duration

/**
 * What an app does for the client core. The core calls all of it on the client's looper and waits for what
 * returns a value.
 */
interface ClientServices {
    val networking: Networking
    val storage: PrivateStorage

    /** The places where the app can keep private keys, the preferred one first. At least one. */
    val keyStores: List<SigningKeyStore>

    /** Read once, when the client begins. Null for an app that plays nothing. */
    val player: MediaPlaying? get() = null

    /** Read once, when the client begins. Null for an app that cannot measure, where loudness normalization has no effect. */
    val loudnessMeter: LoudnessMeasuring? get() = null
    val device: DeviceDescription

    val clock: Clock get() = DeviceClock

    /** Bytes fit for keys. */
    fun randomBytes(count: Int): ByteArray = ByteArray(count).also(random::nextBytes)

    /** One line, which never holds a token or a key. */
    fun log(line: String)
}

private val random = SecureRandom()

interface Clock {
    /** Milliseconds that never go back and that count the time the device sleeps. */
    fun monotonicMillis(): Long

    /** Milliseconds since 1970 in UTC. */
    fun wallMillis(): Long
}

object DeviceClock : Clock {
    override fun monotonicMillis(): Long = SystemClock.elapsedRealtime()
    override fun wallMillis(): Long = System.currentTimeMillis()
}

/** A failure with its reason in words for a person. */
class ServiceException(override val message: String, cause: Throwable? = null) : Exception(message, cause)

/** What the account's other devices and its list of sign-ins show of this one, and what its player plays. */
@Serializable
data class DeviceDescription(
    val name: String,
    val kind: Kind,
    /** A player plays nothing of a kind that is not described. */
    val music: PlayableMedia? = null,
    val video: PlayableMedia? = null,
) {
    @Serializable
    enum class Kind {
        @SerialName("tv") TELEVISION,
        @SerialName("mobile") MOBILE,
        @SerialName("browser") OTHER,
    }
}

/**
 * A device that several people share, such as a television. Its members sign in with a code that they approve on
 * their phone. Nobody can have a PIN without [pins].
 */
class Household(val pins: PinHashing? = null)

data class Argon2Cost(val memoryKib: Int, val iterations: Int, val lanes: Int)

/** Argon2id of version 1.3 (RFC 9106). */
fun interface PinHashing {
    /** This many bytes of the hash. */
    fun argon2id(pin: ByteArray, salt: ByteArray, cost: Argon2Cost, count: Int): ByteArray
}

typealias RequestId = Long
typealias ConnectionId = Long

class HttpRequest internal constructor(
    val id: RequestId,
    val method: String,
    /** It may be signed, so it goes into no log. */
    val url: String,
    val headers: List<HttpHeader>,
    val body: ByteArray,
    /** Without it a 3xx answer is delivered like any other. */
    val followsRedirects: Boolean,
    /** The request fails as timed out when nothing is transferred for this long. Null for the system's time. */
    val inactivityTimeout: Duration?,
)

data class HttpHeader(val name: String, val value: String)

/** Why a request got no whole answer. */
enum class HttpProblem(internal val code: Int) {
    /** No network, no such host, nobody listening, or a certificate that is not trusted. */
    UNREACHABLE(1),
    TIMED_OUT(2),

    /** The connection ended inside the answer. */
    INTERRUPTED(3),

    /** The answer breaks its protocol. */
    INVALID(4),
}

class SocketRequest internal constructor(
    val id: ConnectionId,
    val url: String,
    /** The `Origin` header of the handshake. */
    val origin: String,
    /** The app may end a connection whose message has more bytes; 0 for no limit. */
    val maximumMessageSize: Long,
)

interface Networking {
    /** Reports what the server answers to [answer], now or later. */
    fun start(request: HttpRequest, answer: HttpAnswer)
    fun cancel(request: RequestId)

    /** Opens a WebSocket and reports what becomes of it to [events]. */
    fun open(request: SocketRequest, events: SocketEvents)

    /** Sends one text message. False when the connection did not take it. */
    fun send(text: String, connection: ConnectionId): Boolean
    fun close(connection: ConnectionId)
}

/**
 * Small named entries that outlive the app and that only this user can read, `logouts/a.json` for example.
 * A function that cannot do its work throws a [ServiceException].
 */
interface PrivateStorage {
    /** Null when there is no such entry. */
    fun read(name: String): ByteArray?

    /** Replaces the whole entry. When it fails or is cut off, the earlier one stays. */
    fun write(name: String, bytes: ByteArray)

    /** An entry that does not exist counts as removed. */
    fun remove(name: String)

    /** The full names of the entries whose name begins with this. */
    fun namesBeginningWith(prefix: String): List<String>
}

/** One place that keeps private keys. A function that cannot do its work throws a [ServiceException]. */
interface SigningKeyStore {
    val state: KeyStoreState
    fun create(name: String): SigningKey

    /** Null when there is no such key. */
    fun load(name: String): SigningKey?

    /** A key that does not exist counts as removed. */
    fun remove(name: String)
}

@Serializable
data class KeyStoreState(
    /** Stored sessions name the store of their key by it, so it stays the same for good. */
    val name: String,
    /** What a settings page calls the store, or why it is not usable. */
    val summary: String,
    val usable: Boolean = true,
    /** Something is wrong that a person can mend. */
    val faulty: Boolean = false,
)

interface SigningKey {
    val publicKey: PublicKey

    /** For a [PublicKey.P256] the 64 bytes of r and s of an ECDSA signature with SHA-256, for a [PublicKey.Ed25519] the signature itself. */
    fun signature(input: ByteArray): ByteArray
}

/** The public half of a key, whose kind decides how it signs. Each number has 32 bytes, the most significant one first in [P256]. */
sealed interface PublicKey {
    class P256(internal val x: ByteArray, internal val y: ByteArray) : PublicKey
    class Ed25519(internal val x: ByteArray) : PublicKey
}
