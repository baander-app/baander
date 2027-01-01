package app.baander.client

import android.os.Looper
import java.nio.ByteBuffer
import kotlin.coroutines.resumeWithException
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.suspendCancellableCoroutine
import kotlinx.coroutines.withContext
import kotlinx.serialization.DeserializationStrategy
import kotlinx.serialization.Serializable
import kotlinx.serialization.SerializationException
import kotlinx.serialization.SerializationStrategy
import kotlinx.serialization.json.Json
import kotlinx.serialization.serializer

/**
 * Bånder's client core. It holds the rules of a client: an app names what it wants and shows what it gets.
 *
 * The names and the shapes of their values are in the package's README. Parameters and values are serializable types
 * of the app's choice. A parameter that is null is left out, and members of a value that the type lacks are ignored.
 *
 * Every function may be called from any thread. The core works on the thread of the looper that the client was made
 * with, which has to run until [close] has taken effect there.
 */
class BaanderClient internal constructor(private val core: Core) : AutoCloseable {
    /**
     * The client of one person on their own device, or with a household the one of a device that several people share.
     *
     * The names of a server's data belong to the member who uses the shared device. They fail with `no_active_member`
     * while nobody does, and with `member_changed` when that member's turn ends.
     */
    constructor(services: ClientServices, looper: Looper, household: Household? = null) :
        this(Core(services, household, LooperThread(looper)))

    init {
        core.on {}
    }

    /** Carries out the operation with this name, or reads the present value of a state. It throws a [ClientFailure]. */
    suspend inline fun <reified Value> call(name: String): Value = valueOf(name, NO_PARAMETERS, serializer())

    suspend inline fun <reified Value, reified Parameters> call(name: String, parameters: Parameters): Value =
        valueOf(name, encoded(parameters), serializer())

    /** Carries out an operation whose value does not matter. */
    suspend fun perform(name: String) = carryOut(name, NO_PARAMETERS)

    suspend inline fun <reified Parameters> perform(name: String, parameters: Parameters) = carryOut(name, encoded(parameters))

    /** Reads bytes such as a picture. */
    suspend inline fun <reified Parameters> bytes(name: String, parameters: Parameters): Bytes = bytesOf(name, encoded(parameters))

    /**
     * Carries out an operation that gets a file, such as `books.file`. The [file] has the bytes as they arrive, and all of them
     * when this returns. When it throws, or is cancelled, no more of them come.
     */
    suspend inline fun <reified Parameters> receive(name: String, parameters: Parameters, file: FileReceiver) = fileOf(name, encoded(parameters), file)

    /** Carries out an operation that takes bytes, such as a picture to upload. */
    suspend inline fun <reified Value, reified Parameters> upload(name: String, parameters: Parameters, bytes: Bytes): Value =
        valueOf(name, encoded(parameters), serializer(), bytes)

    /** Follows the state with this name. */
    inline fun <reified Value> watch(name: String): Watch<Value> = watchOf(name, NO_PARAMETERS, serializer())

    inline fun <reified Value, reified Parameters> watch(name: String, parameters: Parameters): Watch<Value> =
        watchOf(name, encoded(parameters), serializer())

    /** An app calls it when the device wakes: a looper's timers stand still while it sleeps, and the core's clock does not. */
    fun deviceAwoke() = core.on(core::askForWakeUp)

    /**
     * Ends the client. What still waits fails with `client_ended`. What the player plays and its buffers are the app's to
     * end then.
     */
    override fun close() = core.on(core::end)

    @PublishedApi
    internal suspend fun <Value> valueOf(name: String, parameters: ByteArray, value: DeserializationStrategy<Value>, bytes: Bytes = NO_BYTES): Value {
        val answer = answer(name, parameters, bytes)
        return withContext(Dispatchers.Default) { decoded(answer.json, value) }
    }

    @PublishedApi
    internal suspend fun carryOut(name: String, parameters: ByteArray) {
        answer(name, parameters)
    }

    @PublishedApi
    internal suspend fun bytesOf(name: String, parameters: ByteArray): Bytes = answer(name, parameters).let { Bytes(it.body, it.bodyType) }

    @PublishedApi
    internal suspend fun fileOf(name: String, parameters: ByteArray, file: FileReceiver) {
        answer { core.callForFile(name, parameters, file, it) }
    }

    @PublishedApi
    internal fun <Value> watchOf(name: String, parameters: ByteArray, value: DeserializationStrategy<Value>): Watch<Value> =
        Watch(core, name, parameters, value)

    private suspend fun answer(name: String, parameters: ByteArray, bytes: Bytes = NO_BYTES): Core.Answer =
        answer { core.call(name, parameters, bytes.data, bytes.type, it) }

    /** What [start] gets, which returns the id of the call. */
    private suspend fun answer(start: (receive: (Result<Core.Answer>) -> Unit) -> Long): Core.Answer = suspendCancellableCoroutine { continuation ->
        // On the client's thread
        var id = 0L
        core.on(hasEnded = { continuation.resumeWithException(ClientFailure.ended()) }) {
            if (continuation.isActive) id = start(continuation::resumeWith)
        }
        continuation.invokeOnCancellation { core.on { core.cancel(id) } }
    }
}

/** Bytes with their media type. */
class Bytes(val data: ByteArray, val type: String)

/** Takes a file as it arrives, on the thread of the app's networking. It may hold the server back by taking its time. */
fun interface FileReceiver {
    /** The next bytes, which nobody changes afterwards. */
    fun take(bytes: ByteBuffer)
}

/** Why an operation failed. */
class ClientFailure(
    /** One or more sentences to show. */
    override val message: String,
    /** `server_unreachable` for example, or the server's own code. */
    val code: String,
    val status: Int? = null,
    val reason: String? = null,
    val retryAfterSeconds: Int? = null,
) : Exception(message) {
    @Serializable
    private class Described(
        val message: String, val code: String, val status: Int? = null, val reason: String? = null, val retryAfterSeconds: Int? = null,
    )

    internal companion object {
        fun ended() = ClientFailure("The client has ended.", "client_ended")

        fun of(json: ByteArray): ClientFailure = try {
            decoded(json, Described.serializer()).run { ClientFailure(message, code, status, reason, retryAfterSeconds) }
        } catch (_: SerializationException) {
            ClientFailure(json.decodeToString(), "internal_error")
        }
    }
}

@PublishedApi
internal val NO_PARAMETERS = ByteArray(0)
private val NO_BYTES = Bytes(ByteArray(0), "")

private val json = Json {
    ignoreUnknownKeys = true
    encodeDefaults = true
    explicitNulls = false
}

@PublishedApi
internal fun <Value> encoded(value: Value, serializer: SerializationStrategy<Value>): ByteArray =
    json.encodeToString(serializer, value).encodeToByteArray()

@PublishedApi
internal inline fun <reified Value> encoded(value: Value): ByteArray = encoded(value, serializer())

internal fun utf8(texts: List<String>): Array<ByteArray> = Array(texts.size) { texts[it].encodeToByteArray() }

internal fun <Value> decoded(bytes: ByteArray, value: DeserializationStrategy<Value>): Value = json.decodeFromString(value, bytes.decodeToString())
