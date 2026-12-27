package app.baander.platform

import java.net.InetAddress
import java.util.Timer
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.TimeUnit
import kotlin.concurrent.timer
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import okhttp3.Response
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import okhttp3.tls.HandshakeCertificates
import okhttp3.tls.HeldCertificate
import org.junit.rules.ExternalResource

/** A Bånder server inside the test with one account and a live connection. */
class TestServer(private val certificate: HeldCertificate? = null, private val everywhere: Boolean = false) : ExternalResource() {
    private val web = MockWebServer()
    private lateinit var health: Timer

    /** What answers a request before the server does. */
    var respond: (RecordedRequest) -> MockResponse? = { null }
    val requests = CopyOnWriteArrayList<RecordedRequest>()

    /** The live connection. */
    @Volatile
    var live: WebSocket? = null

    val address get() = web.url("/").toString().removeSuffix("/")
    val port get() = web.port

    public override fun before() {
        web.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                requests += request
                return respond(request) ?: answer(request)
            }
        }
        certificate?.let { web.useHttps(HandshakeCertificates.Builder().heldCertificate(it).build().sslSocketFactory()) }
        web.start(if (everywhere) InetAddress.getByName("0.0.0.0") else InetAddress.getByName("localhost"), 0)
        // The client gives up a connection that is silent for longer.
        health = timer(period = 5000) { live?.send(liveMessage("health")) }
    }

    public override fun after() {
        health.cancel()
        web.close()
    }

    /** Lets go of the requests that have come, which are kept twice: here and by the server itself. */
    fun forgetRequests() {
        requests.clear()
        while (web.takeRequest(0, TimeUnit.SECONDS) != null) Unit
    }

    /** How often the app has asked for this path. */
    fun count(path: String) = requests.count { it.url.encodedPath == path }

    private fun answer(request: RecordedRequest): MockResponse = when (request.url.encodedPath) {
        "/live" -> json("""{"status":"alive","checks":[]}""")
        "/api/auth/login" ->
            json(
                """{"data":{"user":$ANNA,"accessToken":"access","refreshToken":"refresh","expiresIn":900}}""",
            )
        "/api/auth/me" -> json("""{"data":$ANNA}""")
        "/api/devices" -> json("""{"data":{}}""")
        "/api/ws/tickets" -> json("""{"data":{"ticket":"${"a".repeat(64)}","expiresAt":"2099-01-01T00:00:00+00:00"}}""")
        "/api/ws" -> MockResponse.Builder().webSocketUpgrade(object : WebSocketListener() {
            override fun onOpen(webSocket: WebSocket, response: Response) {
                live = webSocket
            }

            override fun onMessage(webSocket: WebSocket, text: String) {
                if ("live.subscribe" in text) webSocket.send(liveMessage("ready", "catalog"))
            }

            override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
                webSocket.close(code, null)
            }
        }).build()
        else -> MockResponse(code = 404)
    }

    private companion object {
        const val ANNA = """{"publicId":"user_anna","name":"Anna Sørensen","email":"anna@baander.app","roles":["ROLE_USER"],
            "emailVerifiedAt":"2026-01-02T03:04:05Z"}"""
    }
}

fun json(text: String, status: Int = 200): MockResponse =
    MockResponse.Builder().code(status).addHeader("Content-Type", "application/json").body(text).build()

/** What the server says of the subscription, or of changes, to these families. */
fun liveMessage(type: String, vararg families: String) =
    """{"version":1,"type":"live.$type","subscriptionId":"${"a".repeat(32)}","authorizationGeneration":"1",
        "authorizationFingerprint":"${"b".repeat(16)}","families":[${families.joinToString { "\"$it\"" }}],
        "health":{"state":"current","oldestPendingAgeMs":0}}"""
