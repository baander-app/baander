package app.baander.client

import java.io.ByteArrayOutputStream
import java.nio.ByteBuffer

/** The services of an app in memory. A test answers the requests with `respond`. */
internal class FakeServices : ClientServices {
    override val networking = FakeNetwork()
    override val storage = FakeStorage()
    override var keyStores: List<SigningKeyStore> = listOf(FakeKeyStore())
    override var player: MediaPlaying? = null
    override var loudnessMeter: LoudnessMeasuring? = null
    override var device = DeviceDescription("Stue 📺 på første", DeviceDescription.Kind.TELEVISION)
    override val clock = FakeClock()
    val lines = mutableListOf<String>()

    override fun log(line: String) {
        lines += line
    }
}

/** Goes with the computer's clock, and further when the device has slept. */
internal class FakeClock : Clock {
    var sleptMillis = 0L

    override fun monotonicMillis() = System.nanoTime() / 1_000_000 + sleptMillis
    override fun wallMillis() = System.currentTimeMillis() + sleptMillis
}

internal class FakeNetwork : Networking {
    class Response(val status: Int, val headers: List<HttpHeader>, val body: ByteArray)
    class Socket(val request: SocketRequest, val events: SocketEvents)

    /** The answer to a request, or null to leave it open. */
    var respond: (HttpRequest) -> Response? = { null }
    val requests = mutableListOf<HttpRequest>()
    val open = mutableMapOf<RequestId, HttpAnswer>()

    /** The connection that was opened last. */
    var socket: Socket? = null
    val openSockets = mutableSetOf<ConnectionId>()
    val sent = mutableListOf<String>()

    /** What every function throws. */
    var failure: Exception? = null

    /** The open request to this path. */
    fun asked(path: String): HttpAnswer? = requests.lastOrNull { it.id in open && path in it.url }?.let { open[it.id] }

    override fun start(request: HttpRequest, answer: HttpAnswer) {
        failure?.let { throw it }
        requests += request
        val response = respond(request)
        if (response == null) {
            open[request.id] = answer
            return
        }
        answer.head(response.status, response.headers)
        answer.body(ByteBuffer.wrap(response.body))
        answer.done()
    }

    override fun cancel(request: RequestId) {
        open -= request
    }

    override fun open(request: SocketRequest, events: SocketEvents) {
        failure?.let { throw it }
        socket = Socket(request, events)
        openSockets += request.id
    }

    override fun send(text: String, connection: ConnectionId): Boolean {
        failure?.let { throw it }
        sent += text
        return connection in openSockets
    }

    override fun close(connection: ConnectionId) {
        openSockets -= connection
    }
}

internal class FakeStorage : PrivateStorage {
    val entries = mutableMapOf<String, ByteArray>()
    var failure: Throwable? = null

    override fun read(name: String): ByteArray? = entries[name]

    override fun write(name: String, bytes: ByteArray) {
        failure?.let { throw it }
        entries[name] = bytes
    }

    override fun remove(name: String) {
        entries -= name
    }

    override fun namesBeginningWith(prefix: String) = entries.keys.filter { it.startsWith(prefix) }.sorted()
}

internal class FakeKeyStore(private val publicKey: PublicKey = P256) : SigningKeyStore {
    val keys = mutableMapOf<String, SigningKey>()
    var failure: Exception? = null

    override val state = KeyStoreState("keychain", "Keychain")

    override fun create(name: String): SigningKey {
        failure?.let { throw it }
        return FakeKey(publicKey).also { keys[name] = it }
    }

    override fun load(name: String) = keys[name]

    override fun remove(name: String) {
        keys -= name
    }

    companion object {
        val P256 = PublicKey.P256(ByteArray(32) { 0xfb.toByte() }, ByteArray(32) { 2 })
    }
}

internal class FakeKey(override val publicKey: PublicKey) : SigningKey {
    override fun signature(input: ByteArray) = ByteArray(64) { 3 }
}

/** Stands in for Argon2id: the PIN and the salt again and again. */
internal class FakePinHashing : PinHashing {
    val costs = mutableListOf<Argon2Cost>()

    override fun argon2id(pin: ByteArray, salt: ByteArray, cost: Argon2Cost, count: Int): ByteArray {
        costs += cost
        val source = pin + salt
        return ByteArray(count) { source[it % source.size] }
    }
}

/** Notes what it is to measure. A test answers. */
internal class FakeLoudnessMeter : LoudnessMeasuring {
    val asked = mutableListOf<Pair<String, LoudnessAnswer>>()

    override fun measure(url: String, answer: LoudnessAnswer) {
        asked += url to answer
    }
}

/** A player that opens everything and plays nothing. A test reports what becomes of an item with its events. */
internal class FakePlayer(override val abilities: Set<PlayerAbility> = emptySet()) : MediaPlaying {
    /** The items it was given with what reports about them, by how: `open`, `append` or `openBeside`. */
    val items = mutableListOf<Triple<String, PlayerItem, PlayerEvents>>()

    /** Every other command but those about buffers, as `seek 1 12.5` for example. */
    val commands = mutableListOf<String>()
    val buffers = mutableMapOf<BufferId, ByteArrayOutputStream>()

    /** Whether each buffer that ended was whole. */
    val ends = mutableMapOf<BufferId, Boolean>()
    var isPaused = false
    val tracks = mutableListOf<TrackChoice>()

    /** The streams that it cannot tell from others. */
    var unclear = emptySet<Int>()
    val subtitles = mutableListOf<SubtitleFile>()
    val sounds = mutableListOf<List<SoundStage>>()
    var reportOutputs: ((List<AudioOutput>) -> Unit)? = null

    /** Why it cannot play. */
    var failure: ServiceException? = null

    /** No buffer can keep its bytes. */
    var isFull = false

    val item: PlayerItem? get() = items.lastOrNull { it.first == "open" }?.second
    val events: PlayerEvents? get() = items.lastOrNull { it.first == "open" }?.third

    override fun prepare() {
        failure?.let { throw it }
        commands += "prepare"
    }

    override fun open(item: PlayerItem, paused: Boolean, events: PlayerEvents) {
        failure?.let { throw it }
        isPaused = paused
        items += Triple("open", item, events)
    }

    override fun append(item: PlayerItem, events: PlayerEvents) = items.add(Triple("append", item, events))
    override fun openBeside(item: PlayerItem, events: PlayerEvents) = items.add(Triple("openBeside", item, events))

    override fun dropFollowing() = did("dropFollowing")
    override fun close(item: ItemId) = did("close", item)

    override fun setPaused(item: ItemId, paused: Boolean) {
        did("setPaused", item, paused)
        isPaused = paused
    }

    override fun seek(item: ItemId, seconds: Double) = did("seek", item, seconds)
    override fun position(item: ItemId) = 12.5
    override fun setLevel(item: ItemId, level: Double) = did("setLevel", item, level)

    override fun setSound(item: ItemId, sound: List<SoundStage>) {
        sounds += sound
    }

    override fun setAudioDelay(item: ItemId, seconds: Double) = did("setAudioDelay", item, seconds)

    override fun selectTrack(item: ItemId, track: TrackChoice): Boolean {
        tracks += track
        return track.stream !in unclear
    }

    override fun showSubtitleFile(item: ItemId, file: SubtitleFile) = subtitles.add(file)
    override fun hideSubtitleFile(item: ItemId) = did("hideSubtitleFile", item)
    override fun setSubtitleDelay(item: ItemId, seconds: Double) = did("setSubtitleDelay", item, seconds)
    override fun isExact(item: ItemId) = true

    override fun setVolume(volume: Double) = did("setVolume", volume)
    override fun setMuted(muted: Boolean) = did("setMuted", muted)
    override fun setSpeed(speed: Double) = did("setSpeed", speed)
    override fun setExclusive(exclusive: Boolean) = did("setExclusive", exclusive)
    override fun setOutput(name: String) = did("setOutput", "'$name'")

    override fun followOutputs(report: (List<AudioOutput>) -> Unit) {
        reportOutputs = report
    }

    override fun add(bytes: ByteBuffer, buffer: BufferId) {
        if (isFull) throw ServiceException("The disk is full.")
        val part = ByteArray(bytes.remaining()).also(bytes::get)
        buffers.getOrPut(buffer, ::ByteArrayOutputStream).write(part)
    }

    override fun empty(buffer: BufferId) {
        buffers[buffer] = ByteArrayOutputStream()
    }

    override fun end(buffer: BufferId, whole: Boolean) {
        ends[buffer] = whole
    }

    override fun drop(buffer: BufferId) {
        buffers -= buffer
    }

    private fun did(vararg words: Any?) {
        commands += words.joinToString(" ")
    }
}
