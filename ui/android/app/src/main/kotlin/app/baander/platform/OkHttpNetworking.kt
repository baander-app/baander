package app.baander.platform

import app.baander.client.ConnectionId
import app.baander.client.HttpAnswer
import app.baander.client.HttpHeader
import app.baander.client.HttpProblem
import app.baander.client.HttpRequest
import app.baander.client.Networking
import app.baander.client.RequestId
import app.baander.client.ServiceException
import app.baander.client.SocketEvents
import app.baander.client.SocketRequest
import java.io.IOException
import java.net.ProtocolException
import java.net.SocketTimeoutException
import java.net.UnknownHostException
import java.nio.ByteBuffer
import java.security.cert.CertificateException
import java.util.concurrent.ConcurrentHashMap
import javax.net.ssl.SSLPeerUnverifiedException
import okhttp3.Call
import okhttp3.Callback
import okhttp3.HttpUrl
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody.Companion.toRequestBody
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener

/** The client core's requests and its live connection on the app's HTTP client. */
class OkHttpNetworking(private val http: OkHttpClient, private val localNetwork: LocalNetwork) : Networking {
    private val calls = ConcurrentHashMap<RequestId, Call>()
    private val sockets = ConcurrentHashMap<ConnectionId, WebSocket>()

    override fun start(request: HttpRequest, answer: HttpAnswer) {
        val url = addressOf(request.url)
        val call = clientFor(request, url).newCall(
            Request.Builder().url(url).apply {
                for ((name, value) in request.headers) addHeader(name, value)
                method(request.method, if (request.method == "GET" || request.method == "HEAD") null else request.body.toRequestBody())
            }.build(),
        )
        calls[request.id] = call
        call.enqueue(object : Callback {
            override fun onResponse(call: Call, response: Response) {
                try {
                    response.use { deliver(it, answer) }
                } catch (failure: IOException) {
                    report(failure, call, answer, isAnswered = true)
                }
                calls.remove(request.id)
            }

            override fun onFailure(call: Call, e: IOException) {
                report(e, call, answer, isAnswered = false)
                calls.remove(request.id)
            }
        })
    }

    override fun cancel(request: RequestId) {
        calls.remove(request)?.cancel()
    }

    private fun clientFor(request: HttpRequest, url: HttpUrl): OkHttpClient = http.newBuilder().apply {
        followRedirects(request.followsRedirects)
        // Never from an encrypted address to one that is not.
        followSslRedirects(!url.isHttps)
        request.inactivityTimeout?.let { connectTimeout(it).readTimeout(it).writeTimeout(it) }
    }.build()

    private fun deliver(response: Response, answer: HttpAnswer) {
        answer.head(response.code, response.headers.map { (name, value) -> HttpHeader(name, value) })
        val body = response.body.source()
        while (!body.exhausted()) answer.body(ByteBuffer.wrap(body.buffer.readByteArray()))
        answer.done()
    }

    private fun report(failure: IOException, call: Call, answer: HttpAnswer, isAnswered: Boolean) {
        if (call.isCanceled()) return
        val blocked = !isAnswered && isBlocked(call.request().url)
        answer.fail(if (blocked) HttpProblem.UNREACHABLE else problemOf(failure, isAnswered), if (blocked) NOT_ALLOWED else reasonOf(failure))
    }

    override fun open(request: SocketRequest, events: SocketEvents) {
        val handshake = Request.Builder().url(addressOf(request.url)).header("Origin", request.origin).build()
        // The listener can hear of a failure at once, and waits here until the socket is among the others.
        sockets.compute(request.id) { _, _ ->
            http.newWebSocket(handshake, object : WebSocketListener() {
                override fun onOpen(webSocket: WebSocket, response: Response) = events.opened()
                override fun onMessage(webSocket: WebSocket, text: String) = events.received(text)

                override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                    webSocket.close(NORMAL_CLOSURE, null)
                    sockets.remove(request.id)
                    events.closed(reason)
                }

                override fun onFailure(webSocket: WebSocket, t: Throwable, response: Response?) {
                    sockets.remove(request.id)
                    events.failed(if (isBlocked(handshake.url)) NOT_ALLOWED else reasonOf(t))
                }
            })
        }
    }

    override fun send(text: String, connection: ConnectionId): Boolean = sockets[connection]?.send(text) ?: false

    override fun close(connection: ConnectionId) {
        sockets.remove(connection)?.close(NORMAL_CLOSURE, null)
    }

    /** Whether the connection failed because Android keeps the app out of the network that the address belongs to. */
    private fun isBlocked(url: HttpUrl): Boolean {
        if (!localNetwork.isClosed) return false
        return try {
            http.dns.lookup(url.host).any(localNetwork::holds)
        } catch (_: UnknownHostException) {
            url.host.endsWith(".local")
        }
    }

    private companion object {
        const val NORMAL_CLOSURE = 1000
        const val NOT_ALLOWED =
            "Android keeps Bånder out of your home network. Allow \"Nearby devices\" for Bånder in Android's settings."
    }
}

/** The text is not part of the failure, because it can hold a signature or a ticket. */
private fun addressOf(url: String): HttpUrl =
    // OkHttp opens a WebSocket at the address of its handshake.
    (if (url.startsWith("ws")) "http" + url.drop(2) else url).toHttpUrlOrNull() ?: throw ServiceException("This address cannot be opened.")

private fun problemOf(failure: IOException, isAnswered: Boolean): HttpProblem = when {
    failure is SocketTimeoutException -> HttpProblem.TIMED_OUT
    // OkHttp reports a connection that ended too early as a breach of the protocol.
    failure is ProtocolException && failure.message != "unexpected end of stream" -> HttpProblem.INVALID
    isAnswered -> HttpProblem.INTERRUPTED
    else -> HttpProblem.UNREACHABLE
}

private fun reasonOf(failure: Throwable): String = when {
    failure is SocketTimeoutException -> ""
    failure is SSLPeerUnverifiedException -> "The server's certificate is for another address."
    generateSequence(failure, Throwable::cause).any { it is CertificateException } -> "This device does not trust the server's certificate."
    else -> failure.message.orEmpty()
}
