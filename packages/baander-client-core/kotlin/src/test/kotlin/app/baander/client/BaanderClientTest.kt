package app.baander.client

import java.io.IOException
import java.lang.ref.WeakReference
import java.nio.ByteBuffer
import java.nio.charset.StandardCharsets
import java.util.Base64
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.Semaphore
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.async
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

@Serializable
internal data class Session(val signedIn: Boolean, val account: Account? = null) {
    @Serializable
    data class Account(val name: String)
}

@Serializable
internal data class Albums(val rows: List<Album>, val loading: Boolean) {
    @Serializable
    data class Album(val title: String)

    val titles get() = rows.map { it.title }
}

internal class BaanderClientTest {
    private companion object {
        const val PICTURE = "/api/books/files/fyr/r1/r/1.png"
    }

    @Serializable
    private data class Query(val q: String? = null, val sort: String = "title", val genre: String? = null)

    @Serializable
    private data class Picture(val address: String)

    @Serializable
    private data class Changes(val families: List<String>)

    @Test
    fun `an unknown name fails with the core's code and sentence`() = clientTest {
        val failure = thrownBy<ClientFailure> { client().perform("nothing") }
        assertEquals("unknown_name", failure.code)
        assertEquals("The client core has no operation nothing.", failure.message)
    }

    @Test
    fun `a person signs in and reads`() = clientTest {
        val client = signedIn()
        val session: Session = client.call("session")
        assertEquals("Anna Sørensen 🎧", session.account?.name)
        val albums: Albums = client.call("library.albums")
        assertEquals(listOf("Gold"), albums.titles)
        val request = network.requests.last { it.path == "/api/albums" }
        assertEquals("GET", request.method)
        assertTrue(request.headers.any { it.name == "DPoP" })
        assertEquals(1, (services.keyStores.single() as FakeKeyStore).keys.size)
    }

    @Test
    fun `parameters keep their defaults and leave out what is null`() = clientTest {
        val client = signedIn()
        client.perform("library.albums", Query(q = "Blåbærgrød 🫐"))
        val url = network.requests.last { it.path == "/api/albums" }.url
        assertTrue(url, "sort=title" in url && "genre" !in url)
        assertTrue(url, "q=Bl%C3%A5b%C3%A6rgr%C3%B8d%20%F0%9F%AB%90" in url)
    }

    @Test
    fun `text with emoji and Danish letters reaches the services whole`() = clientTest {
        val client = signedIn(live = true)
        connection()
        until("the device") { network.requests.any { it.path == "/api/devices" } }
        val device = network.requests.last { it.path == "/api/devices" }.body.decodeToString()
        assertTrue(device, """"name":"Stue 📺 på første"""" in device)
        services.storage.failure = ServiceException("Disken er fuld 💾 på øen")
        val failure = thrownBy<ClientFailure> { client.perform("server.set", Server("https://andre.baander.app")) }
        assertTrue(failure.message, failure.message.endsWith("Disken er fuld 💾 på øen"))
    }

    @Test
    fun `a body arrives whole from direct and from other buffers`() = clientTest {
        val client = signedIn()
        network.respond = { null }
        val picture = async { client.bytes("library.image", Picture("/api/images/gold")) }
        until("the request") { network.asked("/api/images/gold") != null }
        val answer = checkNotNull(network.asked("/api/images/gold"))
        answer.head(200, listOf(HttpHeader("Content-Type", "image/webp")))
        val direct = ByteBuffer.allocateDirect(8).put("..pic\u0000..".encodeToByteArray())
        direct.position(2).limit(6)
        answer.body(direct)
        answer.body(ByteBuffer.wrap("..ture..".encodeToByteArray(), 2, 4).asReadOnlyBuffer())
        answer.body(ByteBuffer.wrap("..s of".encodeToByteArray(), 2, 4))
        answer.body(ByteBuffer.wrap(" gold".encodeToByteArray()))
        answer.done()
        assertEquals("pic\u0000tures of gold", picture.await().data.decodeToString())
        assertEquals("image/webp", picture.await().type)
    }

    /** An open book, whose files are there. */
    private suspend fun ClientTest.withBook(work: suspend (BaanderClient) -> Unit) {
        val client = signedIn()
        network.respond = { request ->
            when (request.path) {
                "/api/books/fyr" -> json("""{"data":{"publicId":"fyr","title":"Fyrmesteren","authors":[],"state":"readable","revision":"r1","sections":[{"length":10}],"chapters":[]}}""")
                "/api/books/fyr/files" -> json("""{"data":{"url":"/api/books/files/fyr/r1/","expiresAt":"2099-01-01T12:00:00+00:00","revision":"r1"}}""")
                "/api/books/fyr/marks" -> json("""{"data":[]}""")
                else -> null
            }
        }
        val reading = launch { client.watch<JsonObject, Book>("books.reader", Book("fyr")).collect {} }
        until("the files") { network.requests.any { it.path == "/api/books/fyr/files" } }
        delay(20)
        work(client)
        reading.cancel()
    }

    @Serializable
    private data class Book(val bookId: String)

    @Serializable
    private data class FileOfBook(val path: String)

    private suspend fun ClientTest.pictureAsked(): HttpAnswer {
        until("the picture") { network.asked(PICTURE) != null }
        return checkNotNull(network.asked(PICTURE))
    }

    @Test
    fun `a file arrives in pieces, and a slow reader holds the server back`() = clientTest {
        withBook { client ->
            val pieces = LinkedBlockingQueue<String>()
            val goOn = Semaphore(0)
            val file = async {
                client.receive("books.file", FileOfBook("fyr/r1/r/1.png")) {
                    pieces += StandardCharsets.UTF_8.decode(it).toString()
                    goOn.acquire()
                }
            }
            val answer = pictureAsked()
            val server = async(Dispatchers.IO) {
                answer.head(200, emptyList())
                answer.body(ByteBuffer.wrap("one".encodeToByteArray()))
                answer.body(ByteBuffer.wrap("two".encodeToByteArray()))
                answer.done()
            }
            until("the first piece") { pieces.size == 1 }
            delay(50)
            assertEquals("The second waits for the reader.", listOf("one"), pieces.toList())
            assertTrue(file.isActive)
            goOn.release(2)
            server.await()
            file.await()
            assertEquals(listOf("one", "two"), pieces.toList())
        }
    }

    @Test
    fun `a refusal of a file has its words for the core`() = clientTest {
        withBook { client ->
            val pieces = mutableListOf<ByteBuffer>()
            val failure = async { thrownBy<ClientFailure> { client.receive("books.file", FileOfBook("fyr/r1/r/1.png"), pieces::add) } }
            val answer = pictureAsked()
            withContext(Dispatchers.IO) {
                answer.head(503, emptyList())
                answer.body(ByteBuffer.wrap("""{"error":{"message":"The disk is asleep.","code":"asleep"}}""".encodeToByteArray()))
                answer.done()
            }
            assertEquals("The disk is asleep.", failure.await().message)
            assertTrue(pieces.isEmpty())
        }
    }

    @Test
    fun `whoever gives up a file cancels its request, and the thread that brings it goes on`() = clientTest {
        withBook { client ->
            val file = launch { client.receive("books.file", FileOfBook("fyr/r1/r/1.png")) { throw IOException("Nobody reads it.") } }
            val answer = pictureAsked()
            // The core has not said yet where the body goes, and never will.
            val server = async(Dispatchers.IO) { answer.body(ByteBuffer.wrap("one".encodeToByteArray())) }
            delay(20)
            file.cancel()
            until("the end of the request") { network.asked(PICTURE) == null }
            withTimeout(5.seconds) { server.await() }
        }
    }

    @Test
    fun `a watch gives the present value and each change`() = clientTest {
        serve()
        val client = client()
        client.perform("server.set", Server())
        val sessions = valuesOf(client.watch<Session>("session"))
        assertFalse(sessions.next().signedIn)
        client.perform("session.login", Login())
        assertEquals("Anna Sørensen 🎧", sessions.next { it.signedIn }.account?.name)
    }

    @Test
    fun `a watched list grows by its next part and ends with its scope`() = clientTest {
        class Screen {
            var albums: Albums? = null
        }
        val client = signedIn()
        val watch = client.watch<Albums>("library.albums")
        val (collection, left) = Screen().let { screen ->
            val collection = launch { watch.collect { screen.albums = it } }
            until("the first part") { screen.albums?.titles == listOf("Gold") }
            watch.more()
            until("the next part") { screen.albums?.titles == listOf("Gold", "Silver") }
            collection to WeakReference(screen)
        }

        network.respond = { null }
        watch.refresh()
        until("another read") { network.asked("/api/albums") != null }
        assertFalse(isGone(left))
        collection.cancel()
        until("the end of the read") { network.asked("/api/albums") == null }
        until("the end of the receiver") { isGone(left) }
    }

    @Test
    fun `a hidden screen is not read again before it is shown`() = clientTest {
        val client = signedIn(live = true)
        val socket = liveConnection(client)
        val watch = client.watch<Albums>("library.albums")
        // Before the watch begins, as a screen may do.
        watch.hide()
        valuesOf(watch).next { !it.loading }
        network.respond = { null }
        socket.received(live("changed", "catalog"))
        delay(100)
        until("nothing else to do") { thread.idleMillis > 5_000 }
        assertNull(network.asked("/api/albums"))
        watch.show()
        until("another read") { network.asked("/api/albums") != null }
    }

    @Test
    fun `a slow collector gets every report of a change in its order`() = clientTest {
        val client = signedIn(live = true)
        val socket = liveConnection(client)
        val got = mutableListOf<List<String>>()
        launch(start = CoroutineStart.UNDISPATCHED) {
            client.watch<Changes>("live.changes").collect {
                got += it.families
                delay(1)
            }
        }
        repeat(100) {
            socket.received(live("changed", "playlists"))
            socket.received(live("changed", "catalog"))
        }
        until("all reports") { got.size >= 200 }
        assertTrue(got.first().toString(), "playlists" in got[0] && "catalog" !in got[0] && "catalog" in got[1])
        assertEquals(List(100) { got.take(2) }.flatten(), got)
    }

    @Test
    fun `a cancelled call resumes once and cancels its request`() = clientTest {
        val client = signedIn()
        network.respond = { null }
        var resumptions = 0
        val read = launch {
            try {
                client.perform("library.albums")
            } finally {
                resumptions++
            }
        }
        until("the request") { network.asked("/api/albums") != null }
        val answer = checkNotNull(network.asked("/api/albums"))
        read.cancel()
        until("the end of the request") { network.asked("/api/albums") == null }
        answer.head(200, emptyList())
        answer.body(ByteBuffer.wrap("""{"data":[]}""".encodeToByteArray()))
        answer.done()
        delay(20)
        assertTrue(read.isCancelled && read.isCompleted)
        assertEquals(1, resumptions)
    }

    @Test
    fun `the functions may be called from any thread`() = clientTest {
        serve()
        withContext(Dispatchers.Default) {
            val client = BaanderClient(Core(services, null, thread))
            client.perform("server.set", Server())
            val sessions = async { client.watch<Session>("session").first { it.signedIn } }
            client.perform("session.login", Login())
            assertEquals("Anna Sørensen 🎧", sessions.await().account?.name)
            assertEquals(listOf("Gold"), client.watch<Albums>("library.albums").first { !it.loading }.titles)
            client.close()
            assertEquals("client_ended", thrownBy<ClientFailure> { client.perform("session") }.code)
        }
    }

    /** Opens a request and ends the client while it is open. Gives the app's services and what still wants to answer. */
    private suspend fun ClientTest.endedClient(): Pair<WeakReference<FakeServices>, List<HttpAnswer>> {
        val own = FakeServices()
        val client = BaanderClient(Core(own, null, thread))
        client.perform("server.set", Server())
        val login = async { thrownBy<ClientFailure> { client.perform("session.login", Login()) } }
        val watch = async { thrownBy<ClientFailure> { client.watch<JsonObject>("session").collect {} } }
        until("the request") { own.networking.open.isNotEmpty() }
        val answers = own.networking.open.values.toList()

        client.close()
        assertEquals(listOf("client_ended", "client_ended"), listOf(login, watch).map { it.await().code })
        assertTrue(own.networking.open.isEmpty())
        assertEquals("client_ended", thrownBy<ClientFailure> { client.perform("session") }.code)
        client.close()
        return WeakReference(own) to answers
    }

    @Test
    fun `the end of a client fails what waits, and a late answer has no effect`() = clientTest {
        val (_, answers) = endedClient()
        assertEquals(1, answers.size)
        for (answer in answers) {
            answer.head(200, emptyList())
            answer.body(ByteBuffer.wrap("{}".encodeToByteArray()))
            answer.done()
        }
    }

    @Test
    fun `the native reference to the app goes with the client`() = clientTest {
        val open = WeakReference(FakeServices().also { BaanderClient(Core(it, null, thread)) })
        delay(20)
        assertFalse(isGone(open))
        val ended = endedClient().first
        until("the end of the reference") { isGone(ended) }
    }

    @Test
    fun `a client may be closed inside its own event`() = clientTest {
        val client = client()
        val closed = launch(Dispatchers.Unconfined, CoroutineStart.UNDISPATCHED) {
            client.perform("session")
            client.close()
        }
        closed.join()
        assertEquals("client_ended", thrownBy<ClientFailure> { client.perform("session") }.code)
    }

    @Test
    fun `a client whose thread has ended fails what is asked of it`() = clientTest {
        val own = TestThread()
        withContext(own.dispatcher) {}
        val client = BaanderClient(Core(FakeServices(), null, own))
        client.perform("session")
        client.close()
        withContext(Dispatchers.IO) { own.end() }
        assertEquals("client_ended", withTimeout(5.seconds) { thrownBy<ClientFailure> { client.perform("session") } }.code)
        assertEquals("client_ended", withTimeout(5.seconds) { thrownBy<ClientFailure> { client.watch<JsonObject>("session").collect {} } }.code)
        client.deviceAwoke()
        client.close()
    }

    @Test
    fun `an exception of a service becomes a failure and leaves the client working`() = clientTest {
        serve()
        val client = client()
        services.storage.failure = ServiceException("The disk is full.")
        val address = thrownBy<ClientFailure> { client.perform("server.set", Server()) }
        assertEquals("The server address could not be saved: The disk is full.", address.message)
        services.storage.failure = OutOfMemoryError("Nothing is left.")
        val serious = thrownBy<ClientFailure> { client.perform("server.set", Server()) }
        assertEquals("The server address could not be saved: java.lang.OutOfMemoryError: Nothing is left.", serious.message)
        services.storage.failure = null
        client.perform("server.set", Server())

        network.failure = IllegalStateException("There is no network.")
        assertEquals("server_unreachable", thrownBy<ClientFailure> { client.perform("session.login", Login()) }.code)
        network.failure = null

        val keys = services.keyStores.single() as FakeKeyStore
        keys.failure = ServiceException("The key store is locked.")
        val login = thrownBy<ClientFailure> { client.perform("session.login", Login()) }
        assertTrue(login.message, "The key store is locked." in login.message)
        keys.failure = null
        client.perform("session.login", Login())
        assertTrue(client.call<Session>("session").signedIn)
    }

    @Test
    fun `an exception that the core cannot hear of is in the log`() = clientTest {
        signedIn(live = true)
        until("a connection") { network.openSockets.isNotEmpty() }
        network.failure = IllegalStateException("The connection is gone.")
        // The core sends its subscription and registration now.
        connection()
        until("the reason") { "java.lang.IllegalStateException: The connection is gone." in services.lines }
    }

    @Test
    fun `an Ed25519 key signs with EdDSA`() = clientTest {
        services.keyStores = listOf(FakeKeyStore(PublicKey.Ed25519(ByteArray(32) { 0xfb.toByte() })))
        signedIn()
        val proof = network.requests.last { it.path == "/api/auth/login" }.headers.first { it.name == "DPoP" }.value
        val (header, _, signature) = proof.split('.').map { Base64.getUrlDecoder().decode(it) }
        assertTrue(header.decodeToString(), """"alg":"EdDSA"""" in header.decodeToString())
        val x = Base64.getUrlEncoder().withoutPadding().encodeToString(ByteArray(32) { 0xfb.toByte() })
        assertTrue(header.decodeToString(), """"x":"$x"""" in header.decodeToString())
        assertArrayEquals(ByteArray(64) { 3 }, signature)
    }

    @Test
    fun `a device that wakes does at once what was due while it slept`() = clientTest {
        val client = signedIn(live = true)
        // Nobody answers this connection, which the core gives up after 15 seconds.
        until("nothing else to do") { network.openSockets.isNotEmpty() && thread.idleMillis > 5_000 }
        services.clock.sleptMillis += 16_000
        delay(50)
        assertFalse(network.openSockets.isEmpty())
        client.deviceAwoke()
        until("the end of the connection") { network.openSockets.isEmpty() }
    }

    @Test
    fun `a wake-up is asked for once, and again when its time changes or the device wakes`() = clientTest {
        val core = Core(services, null, thread)
        core.on {}
        val due = services.clock.monotonicMillis() + 60_000
        core.wakeAt(due)
        val before = thread.wakeUpsAskedFor
        core.wakeAt(due)
        assertEquals(before, thread.wakeUpsAskedFor)
        core.wakeAt(due - 1)
        core.askForWakeUp()
        assertEquals(before + 2, thread.wakeUpsAskedFor)
        core.end()
    }

    @Test
    fun `an app needs a place for its keys`() {
        val thrown = thrownBy<IllegalStateException> {
            clientTest {
                services.keyStores = emptyList()
                client()
            }
        }
        assertEquals("A client needs at least one key store.", thrown.message)
    }
}
