package app.baander.playback.sound

import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.client.Loudness
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.TimeUnit
import kotlin.math.PI
import kotlin.math.sin
import mockwebserver3.Dispatcher
import mockwebserver3.MockResponse
import mockwebserver3.MockWebServer
import mockwebserver3.RecordedRequest
import mockwebserver3.SocketEffect
import okhttp3.OkHttpClient
import okio.Buffer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class LoudnessServiceTest {
    private val server = MockWebServer()

    /** What the server does with the file that it is asked for. */
    private var answer: MockResponse.Builder.() -> Unit = {}

    private var isMetered = false
    private var isNormalizing = true
    private val service = LoudnessService(OkHttpClient(), { isMetered }, { isNormalizing })

    @Before
    fun start() {
        server.dispatcher = object : Dispatcher() {
            override fun dispatch(request: RecordedRequest): MockResponse {
                val file = asset(request.url.pathSegments.last())
                // Of an MP4 file the list of its samples is read first, which is at the end.
                val start = request.headers["Range"]?.removePrefix("bytes=")?.removeSuffix("-")?.toInt() ?: 0
                val response = MockResponse.Builder().body(Buffer().write(file, start, file.size - start))
                if (start > 0) response.code(206).setHeader("Content-Range", "bytes $start-${file.size - 1}/${file.size}")
                return response.apply(answer).build()
            }
        }
        server.start()
    }

    @After
    fun stop() = server.close()

    private fun asset(name: String) = InstrumentationRegistry.getInstrumentation().context.assets.open(name).use { it.readBytes() }

    /** An address with something in it that nobody may read. */
    private fun address(name: String) = server.url("/$name?signature=$SECRET").toString()

    /** The tone that the files hold, which scripts/make-test-songs.sh has made. */
    private fun tone(rate: Int): Loudness {
        val samples = ByteBuffer.allocateDirect(FRAMES * 8).order(ByteOrder.nativeOrder())
        repeat(FRAMES) { frame -> (0.5 * sin(2 * PI * 440 * frame / rate)).toFloat().let { samples.putFloat(it).putFloat(it) } }
        samples.flip()
        return checkNotNull(Loudness.measured(rate, 2) { it.write(samples); true })
    }

    @Test
    fun aFileHasTheLoudnessOfItsSamples() {
        // The other encoders change the level of a tone that is so short.
        for ((name, rate, tolerance) in listOf(
            Triple("first.flac", 44_100, 0.1), Triple("first.mp3", 44_100, 0.35), Triple("first.m4a", 44_100, 0.35),
            Triple("first.ogg", 44_100, 0.35), Triple("first.opus", 48_000, 0.35),
        )) {
            val measured = checkNotNull(service.loudnessOf(address(name))) { name }
            assertEquals(name, tone(rate).integratedLufs, measured.integratedLufs, tolerance)
            assertEquals(name, rate to 2, measured.sampleRate to measured.channels)
        }
    }

    @Test
    fun nothingIsFetchedOnAMeteredConnectionOrWithoutNormalization() {
        isMetered = true
        assertNull(service.loudnessOf(address("first.flac")))
        isMetered = false
        isNormalizing = false
        assertNull(service.loudnessOf(address("first.flac")))
        assertEquals(0, server.requestCount)
        isNormalizing = true
        assertNotNull(service.loudnessOf(address("first.flac")))
    }

    @Test
    fun aPartOfASongIsNotMeasured() {
        answer = { breakOff() }
        assertNull(service.loudnessOf(address("first.flac")))
    }

    /** Sends a second of the song, which the meter could measure, and ends the connection. */
    private fun MockResponse.Builder.breakOff() {
        val file = asset("first.flac")
        body(Buffer().write(file, 0, file.size * 3 / 4)).setHeader("Content-Length", file.size)
        onResponseEnd(SocketEffect.ShutdownConnection)
    }

    @Test
    fun failuresLeaveTheAddressOutOfTheLog() {
        for (failure in listOf<MockResponse.Builder.() -> Unit>({ breakOff() }, { code(403) }, { body(Buffer().write(ByteArray(5000))) })) {
            answer = failure
            assertNull(service.loudnessOf(address("first.flac")))
        }
        val closed = address("first.flac")
        server.close()
        assertNull(service.loudnessOf(closed))

        val log = ProcessBuilder("logcat", "-d", "--pid=${android.os.Process.myPid()}").redirectErrorStream(true).start()
        val lines = log.inputStream.bufferedReader().readText()
        assertTrue(log.waitFor(10, TimeUnit.SECONDS))
        assertTrue("A song could not be measured" in lines)
        assertFalse(SECRET in lines)
    }

    private companion object {
        const val FRAMES = 57_331
        const val SECRET = "c2VjcmV0"
    }
}
