package app.baander.playback.video

import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.PlayerItem.Source
import app.baander.playback.PlayerRule
import app.baander.playback.Told
import app.baander.playback.asset
import app.baander.playback.song
import app.baander.playback.until
import java.util.concurrent.CopyOnWriteArrayList
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import mockwebserver3.SocketEffect
import okio.Buffer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** A film that the server makes while it plays, in parts of 2 seconds. */
@RunWith(AndroidJUnit4::class)
class StreamTest {
    @get:Rule
    internal val player = PlayerRule()
    private val server = MockWebServer()
    private val asked = CopyOnWriteArrayList<String>()

    /** The parts of the film that the playlists name. */
    @Volatile
    private var parts = 4

    /** What the server answers in place of a part of the film. */
    @Volatile
    private var instead: (name: String) -> MockResponse? = { null }

    @Before
    fun serve() {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val name = request.url.pathSegments.last()
                asked += name
                if (name.endsWith(".m3u8") && name != "stream.m3u8") return answer(Buffer().writeUtf8(playlist(name)))
                return instead(name) ?: answer(Buffer().write(asset(name)))
            }
        }
        server.start()
    }

    @After
    fun close() = server.close()

    private fun answer(body: Buffer) = MockResponse.Builder().body(body).build()

    /** The sound has a fifth part that is almost empty. */
    private fun playlist(name: String): String {
        val whole = asset(name).decodeToString()
        if (parts == 4) return whole
        val lines = whole.lines()
        return lines.take(lines.indexOfFirst { it.endsWith("-$parts.m4s") } - 1).joinToString("\n", postfix = "\n")
    }

    private fun open(): Told = player.openFilm(song(1, Source.Address(server.url("/stream.m3u8").toString()), isVideo = true))

    private fun wait(seconds: Int) = MockResponse.Builder().code(503).addHeader("Retry-After", seconds).build()

    @Test
    fun aPartThatIsNotMadeYetIsWaitedFor() {
        // More often than ExoPlayer would try by itself.
        instead = { name -> wait(1).takeIf { name == "stream-picture-2.m4s" && asked.count { it == name } <= 6 } }
        val told = open()
        until("the end", seconds = 40) { told.end != null }
        assertEquals("ended FINISHED", told.end)
        assertEquals(7, asked.count { it == "stream-picture-2.m4s" })
        val waits = told.all.indexOf("waits")
        assertTrue(told.all.toString(), waits > 0 && told.all.drop(waits).contains("goes on"))
    }

    @Test
    fun aStreamGrowsWhileItPlays() {
        parts = 2
        val told = open()
        until("the start") { told.positions.any { it > 1 } }
        assertTrue("It is no broadcast, which begins at its end.", told.positions.first() < 1)
        assertNull("The core knows it from the server.", told.duration)
        parts = 4
        until("the end", seconds = 40) { told.end != null }
        assertEquals("ended FINISHED", told.end)
        assertEquals(8.0, told.positions.last(), 0.5)
        assertEquals(told.positions.sorted(), told.positions)
    }

    @Test
    fun aStreamThatHasEndedAtTheServerFailsSoThatTheCoreAsksForAnother() {
        val told = openUntilThirdPartGets(MockResponse(code = 410))
        until("the failure") { told.end != null }
        assertEquals("ended FAILED", told.end)
        assertEquals("It has played what there is.", 4.0, told.positions.last(), 0.5)
    }

    /** ExoPlayer fails at once when that answer comes before it plays, whatever it has. */
    private fun openUntilThirdPartGets(answer: MockResponse): Told {
        instead = { name -> wait(1).takeIf { name.endsWith("-2.m4s") } }
        val told = open()
        until("the start") { told.positions.isNotEmpty() }
        instead = { name -> answer.takeIf { name.endsWith("-2.m4s") } }
        return told
    }

    private val broken = MockResponse.Builder().onResponseStart(SocketEffect.CloseSocket()).build()

    @Test
    fun aConnectionThatBreaksForAMomentDoesNotEndTheFilm() {
        instead = { name -> broken.takeIf { name == "stream-picture-2.m4s" && asked.count { it == name } <= 3 } }
        val told = open()
        until("the end", seconds = 30) { told.end != null }
        assertEquals("ended FINISHED", told.end)
    }

    @Test
    fun anOutageEndsTheFilmSoonAfterWhatThereIs() {
        // The core then waits for the server, and opens the film again where it was.
        val told = openUntilThirdPartGets(broken)
        until("the failure") { told.end != null }
        assertEquals("ended FAILED", told.end)
        assertEquals(4.0, told.positions.last(), 0.5)
    }
}
