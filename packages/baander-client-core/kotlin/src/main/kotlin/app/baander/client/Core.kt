package app.baander.client

import java.nio.ByteBuffer
import java.util.concurrent.CompletableFuture

/** What the native client works with. All of it but [on] and what calls it runs on the client's thread. */
internal class Core(val services: ClientServices, val household: Household?, private val thread: CoreThread) {
    class Answer(val json: ByteArray, val body: ByteArray, val bodyType: String)

    private class Receiver(val isWatch: Boolean, val receive: (Result<Answer>) -> Unit)

    /**
     * A request that can fill a buffer of the player. Between its head and the core's word where the body goes, what
     * arrives of it waits here.
     */
    private class Filling(val buffer: BufferId) {
        var hasHead = false
        var goesIntoBuffer: Boolean? = null
        val waiting = mutableListOf<() -> Unit>()

        val waits get() = hasHead && goesIntoBuffer == null
    }

    /**
     * A request for a file. The thread that brings its body waits there, first for the core's word that the body is the file and
     * then for the [receiver].
     */
    class Arriving(private val receiver: FileReceiver) {
        private val isFile = CompletableFuture<Boolean>()

        fun decide(isFile: Boolean) {
            this.isFile.complete(isFile)
        }

        /** False for bytes that belong to the core, such as those of a refusal. */
        fun take(bytes: ByteBuffer): Boolean = isFile.get().also { if (it) receiver.take(bytes) }
    }

    var player: MediaPlaying? = null
        private set
    private var loudnessMeter: LoudnessMeasuring? = null

    /** 0 before the client has begun and once it has ended. */
    private var client = 0L
    private var hasBegun = false

    /** What still waits: a call for its one answer, a watch for the failure that ends it. */
    private val receivers = mutableMapOf<Long, Receiver>()
    private val keys = mutableMapOf<Long, SigningKey>()
    private val fillings = mutableMapOf<RequestId, Filling>()
    /** By the calls that get the files. */
    private val fileReceivers = mutableMapOf<Long, FileReceiver>()
    private val arrivals = mutableMapOf<RequestId, Arriving>()
    private var wakeUpAt = NEVER
    private var isAwaited = false

    val isOnItsThread get() = thread.isCurrent

    /** Carries this out on the client's thread, at once when that is the present one: the core takes calls inside its callbacks. */
    fun on(task: () -> Unit) = on(hasEnded = {}, task)

    /** The same for somebody who waits: once the thread has ended nothing is carried out, and [hasEnded] is called here. */
    fun on(hasEnded: () -> Unit, task: () -> Unit) {
        if (thread.isCurrent) return carryOut(task)
        if (!thread.post { carryOut(task) }) hasEnded()
    }

    /** The same for what is of no use after the end of the client. */
    fun onClient(task: (Long) -> Unit) = on { if (client != 0L) task(client) }

    private fun carryOut(task: () -> Unit) {
        begin()
        task()
    }

    private fun begin() {
        if (hasBegun) return
        hasBegun = true
        player = services.player
        loudnessMeter = services.loudnessMeter
        client = Native.create(
            Callbacks(this),
            services.keyStores.size,
            plays = player != null,
            abilities = player?.abilities.orEmpty().sumOf { it.bit },
            encoded(services.device),
            household = household != null,
            pins = household?.pins != null,
            measures = loudnessMeter != null,
        )
        check(client != 0L) { "A client needs at least one key store." }
    }

    fun end() {
        val ending = client
        if (ending == 0L) return
        client = 0
        Native.destroy(ending)
        fillings.clear()
        fileReceivers.clear()
        for (arriving in arrivals.values) arriving.decide(isFile = false)
        arrivals.clear()
        val left = receivers.values.toList()
        receivers.clear()
        for (receiver in left) receiver.receive(Result.failure(ClientFailure.ended()))
    }

    fun call(name: String, parameters: ByteArray, body: ByteArray, type: String, receive: (Result<Answer>) -> Unit): Long =
        start(Receiver(isWatch = false, receive)) { Native.call(client, name.encodeToByteArray(), parameters, body, type.encodeToByteArray()) }

    fun callForFile(name: String, parameters: ByteArray, file: FileReceiver, receive: (Result<Answer>) -> Unit): Long =
        start(Receiver(isWatch = false, receive)) { Native.callForFile(client, name.encodeToByteArray(), parameters).also { fileReceivers[it] = file } }

    fun watch(name: String, parameters: ByteArray, receive: (Result<Answer>) -> Unit): Long =
        start(Receiver(isWatch = true, receive)) { Native.watch(client, name.encodeToByteArray(), parameters) }

    private fun start(receiver: Receiver, start: () -> Long): Long {
        if (client == 0L) {
            receiver.receive(Result.failure(ClientFailure.ended()))
            return 0
        }
        return start().also { receivers[it] = receiver }
    }

    fun tell(id: Long, command: Int) {
        if (client != 0L) Native.tell(client, id, command)
    }

    fun cancel(id: Long) {
        receivers.remove(id)
        fileReceivers.remove(id)
        if (client != 0L) Native.cancel(client, id)
    }

    fun report(event: Int, id: Long, value: Double = 0.0) = onClient { Native.playerEvent(it, event, id, value) }

    // What the core asks

    fun deliver(id: Long, result: Result<Answer>) {
        if (id == 0L) result.onFailure { services.log(it.message.orEmpty()) }
        fileReceivers.remove(id)
        val receiver = receivers[id] ?: return
        if (!receiver.isWatch || result.isFailure) receivers.remove(id)
        receiver.receive(result)
    }

    /** The core repeats it with every task, and nothing changes in between most of the time. */
    fun wakeAt(millis: Long) {
        if (isAwaited && millis == wakeUpAt) return
        wakeUpAt = millis
        askForWakeUp()
    }

    /** The core may not run inside its own request for a wake-up, which also comes before there is a client. */
    fun askForWakeUp() {
        isAwaited = wakeUpAt != NEVER
        if (!isAwaited) return thread.cancelWakeUp()
        thread.wakeUpAfter((wakeUpAt - services.clock.monotonicMillis()).coerceAtLeast(0)) {
            isAwaited = false
            if (client != 0L) Native.run(client)
        }
    }

    // Requests

    fun startRequest(request: HttpRequest, buffer: BufferId) {
        val arriving = fileReceivers[buffer]?.let(::Arriving)
        if (arriving != null) arrivals[request.id] = arriving else if (buffer != 0L) fillings[request.id] = Filling(buffer)
        val answer = HttpAnswer(this, request.id, arriving)
        try {
            services.networking.start(request, answer)
        } catch (failure: Throwable) {
            answer.fail(HttpProblem.UNREACHABLE, reasonOf(failure))
        }
    }

    fun openSocket(request: SocketRequest) {
        val events = SocketEvents(this, request.id)
        try {
            services.networking.open(request, events)
        } catch (failure: Throwable) {
            events.failed(reasonOf(failure))
        }
    }

    fun cancelRequest(id: RequestId) {
        fillings.remove(id)
        arrivals.remove(id)?.decide(isFile = false)
        services.networking.cancel(id)
    }

    fun receivedHead(id: RequestId, status: Int, headers: List<HttpHeader>) {
        if (client == 0L) return
        fillings[id]?.hasHead = true
        Native.httpHead(client, id, status, utf8(headers.flatMap { listOf(it.name, it.value) }))
    }

    fun receiveBody(id: RequestId, intoBuffer: Boolean) {
        arrivals[id]?.decide(intoBuffer)
        val filling = fillings[id] ?: return
        filling.goesIntoBuffer = intoBuffer
        if (intoBuffer) player?.empty(filling.buffer)
        filling.waiting.forEach { it() }
        filling.waiting.clear()
    }

    fun received(id: RequestId, bytes: ByteBuffer) {
        if (client == 0L) return
        val filling = fillings[id]
        when {
            filling?.waits == true -> filling.waiting += { received(id, bytes) }
            filling?.goesIntoBuffer == true -> fill(filling.buffer, bytes)
            bytes.isDirect -> Native.httpBodyDirect(client, id, bytes, bytes.position(), bytes.remaining())
            else -> Native.httpBody(client, id, bytes.toArray())
        }
    }

    private fun fill(buffer: BufferId, bytes: ByteBuffer) {
        try {
            player?.add(bytes, buffer)
            report(BUFFER_GREW, buffer)
        } catch (failure: Throwable) {
            services.log(reasonOf(failure))
            report(BUFFER_FAILED, buffer)
        }
    }

    fun finished(id: RequestId, error: Int, detail: String) {
        if (client == 0L) return
        val filling = fillings[id]
        if (filling?.waits == true) {
            filling.waiting += { finished(id, error, detail) }
            return
        }
        fillings.remove(id)
        arrivals.remove(id)
        Native.httpDone(client, id, error, detail.encodeToByteArray())
    }

    fun measureLoudness(id: Long, url: String) {
        val answer = LoudnessAnswer(this, id)
        try {
            loudnessMeter?.measure(url, answer)
        } catch (failure: Throwable) {
            services.log(reasonOf(failure))
            answer.measured(null)
        }
    }

    // Keys

    fun open(key: SigningKey, id: Long): ByteArray {
        keys[id] = key
        return descriptionOf(key.publicKey)
    }

    fun key(id: Long): SigningKey = keys[id] ?: throw ServiceException("The key is not open.")

    fun closeKey(id: Long) {
        keys.remove(id)
    }

    companion object {
        const val NEVER = Long.MAX_VALUE
        const val BUFFER_WANTED = 10
        private const val BUFFER_GREW = 11
        private const val BUFFER_FAILED = 12
    }
}

/** Its own array when these bytes are all of it. */
private fun ByteBuffer.toArray(): ByteArray = if (hasArray() && remaining() == array().size) array() else ByteArray(remaining()).also(::get)

/** An app's own exception has words for a person, and any other at least its kind. */
internal fun reasonOf(thrown: Throwable): String = if (thrown is ServiceException) thrown.message else thrown.toString()
