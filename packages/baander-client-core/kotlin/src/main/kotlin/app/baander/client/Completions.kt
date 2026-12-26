package app.baander.client

import java.nio.ByteBuffer

/**
 * Takes what the server answers to one request, from any thread. It does nothing any more once the core has
 * cancelled the request or the client has ended.
 */
class HttpAnswer internal constructor(private val core: Core, private val id: RequestId) {
    fun head(status: Int, headers: List<HttpHeader>) = core.on { core.receivedHead(id, status, headers) }

    /**
     * The next part of the body, which nobody may change afterwards. From a direct buffer the bytes go to the core,
     * or to a file of the player, without a copy in between.
     */
    fun body(bytes: ByteBuffer) = core.on { core.received(id, bytes) }

    fun done() = core.on { core.finished(id, COMPLETE, "") }

    /** The reason is the system's words for the problem. */
    fun fail(problem: HttpProblem, reason: String) = core.on { core.finished(id, problem.code, reason) }

    private companion object {
        const val COMPLETE = 0
    }
}

/** Takes what became of one measurement, from any thread. It does nothing any more once the client has ended. */
class LoudnessAnswer internal constructor(private val core: Core, private val id: Long) {
    /** Null for media that could not be measured, or not now: the core asks again when the song starts the next time. */
    fun measured(loudness: Loudness?) = core.onClient { Native.loudnessMeasured(it, id, loudness?.numbers) }
}

/**
 * Takes what becomes of one WebSocket, from any thread. It does nothing any more once the core has closed the
 * connection or the client has ended.
 */
class SocketEvents internal constructor(private val core: Core, private val id: ConnectionId) {
    fun opened() = core.onClient { Native.socketOpened(it, id) }

    /** One whole text message. */
    fun received(text: String) = core.onClient { Native.socketReceived(it, id, text.encodeToByteArray()) }

    /** The server has closed the connection. */
    fun closed(reason: String) = core.onClient { Native.socketEnded(it, id, false, reason.encodeToByteArray()) }

    /** The connection never opened or broke. */
    fun failed(reason: String) = core.onClient { Native.socketEnded(it, id, true, reason.encodeToByteArray()) }
}
