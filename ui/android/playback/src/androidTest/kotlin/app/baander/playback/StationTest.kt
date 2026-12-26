package app.baander.playback

import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.PlayerItem.Source
import java.util.concurrent.CopyOnWriteArrayList
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockResponseBody
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import mockwebserver3.SocketEffect
import okio.Buffer
import okio.BufferedSink
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** Radio stations and songs from a server in the test. */
@RunWith(AndroidJUnit4::class)
class StationTest {
    @get:Rule
    internal val player = PlayerRule()
    private val server = MockWebServer()
    private val asked = CopyOnWriteArrayList<String>()
    private val began = System.nanoTime()

    @Volatile
    private var isOnAir = true

    @Before
    fun serve() {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val name = request.url.pathSegments.last()
                asked += name
                return when {
                    name == "refused.flac" -> MockResponse(code = 403)
                    name == "listen.pls" -> answer("audio/x-scpls", Buffer().writeUtf8("[playlist]\nFile1=${server.url("/live")}\n"))
                    name == "live" -> MockResponse.Builder().addHeader("Content-Type", "audio/mpeg").body(endless)
                        .onResponseEnd(SocketEffect.ShutdownConnection).build()
                    name == "broadcast.m3u8" -> answer("application/vnd.apple.mpegurl", Buffer().writeUtf8(broadcast()))
                    else -> answer("application/octet-stream", Buffer().write(asset(name.substringAfter("part-"))))
                }
            }
        }
        server.start()
    }

    @After
    fun close() {
        isOnAir = false
        server.close()
    }

    private fun answer(type: String, body: Buffer) = MockResponse.Builder().addHeader("Content-Type", type).body(body).build()

    /** The same 2 seconds again and again, twice as fast as they sound. */
    private val endless = object : MockResponseBody {
        override val contentLength = -1L

        override fun writeTo(sink: BufferedSink) {
            val song = asset("station.mp3")
            while (isOnAir) {
                sink.write(song).flush()
                Thread.sleep(1000)
            }
        }
    }

    /** The last minute of what has been on the air by now, in parts of 2 seconds. After the sixth one the first comes again. */
    private fun broadcast(): String {
        val first = ((System.nanoTime() - began) / 2_000_000_000).toInt()
        val parts = (first..<first + 30).joinToString("") { "#EXT-X-DISCONTINUITY\n#EXTINF:2.0,\n$it-part-station-${it % 6}.ts\n" }
        return "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:2\n#EXT-X-MEDIA-SEQUENCE:$first\n#EXT-X-DISCONTINUITY-SEQUENCE:$first\n$parts"
    }

    private fun open(name: String) = player.open(song(1, Source.Address(server.url("/$name").toString())))

    @Test
    fun aStationPlaysUntilItEnds() {
        val told = open("listen.pls")
        until("the sound") { told.positions.any { it > 2.5 } }
        assertNull("It has none.", told.duration)
        isOnAir = false
        until("the end") { told.end != null }
        assertEquals("ended FINISHED", told.end)
        assertEquals(listOf("listen.pls", "live"), asked)
    }

    @Test
    fun theTimeOfABroadcastRunsAlthoughItsWindowMoves() {
        val told = open("broadcast.m3u8")
        until("the broadcast", seconds = 30) { told.positions.any { it > 8 } }
        assertTrue(told.positions.toString(), told.positions.first() < 1)
        val oldest = asked.filter { "part" in it }.minOf { it.substringBefore('-').toInt() }
        assertTrue("It begins with part $oldest of the first 30.", oldest > 20)
        assertEquals(told.positions.sorted(), told.positions)
        assertNull(told.duration)
    }

    @Test
    fun anAddressThatTheServerRefusesFailsAtOnce() {
        val told = open("refused.flac")
        until("the refusal", seconds = 2) { told.end != null }
        assertEquals(listOf("ended FAILED"), told.all)
        assertEquals(listOf("refused.flac"), asked)
    }

    @Test
    fun aSongFromTheServerHasItsDuration() {
        val told = open("first.flac")
        until("its duration") { told.duration != null }
        assertEquals(57_331 / 44_100.0, told.duration ?: 0.0, 0.002)
    }
}
