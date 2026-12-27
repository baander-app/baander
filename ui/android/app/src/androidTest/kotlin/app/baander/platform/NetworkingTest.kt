package app.baander.platform

import androidx.test.ext.junit.runners.AndroidJUnit4
import java.net.Inet4Address
import java.net.NetworkInterface
import java.net.ServerSocket
import java.net.UnknownHostException
import kotlin.concurrent.thread
import kotlin.time.Duration.Companion.minutes
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.async
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first
import kotlinx.serialization.Serializable
import mockwebserver3.MockResponse
import mockwebserver3.SocketEffect
import okhttp3.Dns
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** The client core's requests and its live connection on this device. */
@RunWith(AndroidJUnit4::class)
class NetworkingTest {
    @get:Rule
    val server = TestServer()

    @get:Rule
    val elsewhere = TestServer()

    @get:Rule
    val clients = TestClients()

    @Serializable
    private data class Registration(val registration: Answer) {
        @Serializable
        data class Answer(val open: Boolean, val checked: Boolean)
    }

    @Serializable
    private data class Changes(val families: List<String>)

    private fun redirectTo(address: String) = MockResponse.Builder().code(302).addHeader("Location", address).build()

    @Test
    fun aRedirectReachesTheCoreWhenItAskedForNone() = clientTest {
        server.respond = { redirectTo("${elsewhere.address}/live") }
        assertEquals("server_moved", clients.start().problemWith(server.address)?.code)
        assertEquals(1, server.requests.size)
        assertEquals(0, elsewhere.requests.size)
    }

    @Test
    fun aRedirectIsFollowedWhenTheCoreAsks() = clientTest {
        server.respond = { redirectTo("${elsewhere.address}/registration") }
        elsewhere.respond = { json("""{"data":{"open":false}}""") }
        val client = clients.start()
        client.perform("server.set", Address(server.address))
        client.perform("session.checkRegistration")
        assertFalse(client.watch<Registration>("session").first { it.registration.checked }.registration.open)
    }

    @Test
    fun eachWayToFailHasItsReason() = clientTest {
        val unknown = "music.baander.app"
        val client = clients.start(dns = { host -> if (host == unknown) throw UnknownHostException(host) else Dns.SYSTEM.lookup(host) })
        server.respond = { MockResponse.Builder().body("x".repeat(100_000)).onResponseBody(SocketEffect.CloseSocket()).build() }
        assertEquals("connection_lost", client.problemWith(server.address)?.code)

        server.respond = { MockResponse.Builder().onResponseStart(SocketEffect.Stall).build() }
        val late = checkNotNull(client.problemWith(server.address))
        assertEquals("server_timeout: The server did not answer in time.", "${late.code}: ${late.message}")

        ServerSocket(0).use { socket ->
            thread {
                socket.accept().use {
                    it.getInputStream().read()
                    it.getOutputStream().write("SSH-2.0-OpenSSH_10.2\r\n".encodeToByteArray())
                }
            }
            assertEquals("answer_invalid", client.problemWith("http://localhost:${socket.localPort}")?.code)
        }

        elsewhere.after()
        assertEquals("server_unreachable", client.problemWith(elsewhere.address)?.code)
        assertEquals("server_unreachable", client.problemWith("https://$unknown")?.code)
    }

    @Test
    fun aServerWithoutEncryptionIsReachedInTheLocalNetwork() = clientTest {
        val near = TestServer(everywhere = true).apply { before() }
        val here = NetworkInterface.getNetworkInterfaces().asSequence().flatMap { it.inetAddresses.asSequence() }
            .first { it is Inet4Address && it.isSiteLocalAddress }
        try {
            assertNull(clients.start().problemWith("http://${here.hostAddress}:${near.port}")?.message)
        } finally {
            near.after()
        }
    }

    @Test
    fun theLiveConnectionOutlivesTheTimeLimitsOfRequests() = clientTest(limit = 3.minutes) {
        val client = clients.start()
        client.signIn(server)
        client.awaitLiveConnection()
        val connection = checkNotNull(server.live)

        delay(httpClient().readTimeoutMillis + 10_000L)
        val changes = async(start = CoroutineStart.UNDISPATCHED) { client.watch<Changes>("live.changes").first() }
        connection.send(liveMessage("changed", "catalog"))
        assertTrue("catalog" in changes.await().families)
        assertEquals(1, server.count("/api/ws"))
    }
}
