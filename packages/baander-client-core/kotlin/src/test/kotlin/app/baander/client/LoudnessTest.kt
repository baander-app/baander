package app.baander.client

import java.nio.ByteBuffer
import java.nio.ByteOrder
import kotlin.concurrent.thread
import kotlin.math.PI
import kotlin.math.sin
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** The measurement of decoded samples, which needs no client and none of its threads. */
internal class LoudnessTest {
    private val frames = 24_000
    private val stereo = 2 * Float.SIZE_BYTES

    /** Half a second of a tone at 0.4 of full scale in stereo, as the core's own tests have it. */
    private val tone: ByteBuffer = ByteBuffer.allocateDirect(frames * stereo).order(ByteOrder.nativeOrder()).apply {
        repeat(frames) { frame ->
            val value = (0.4 * sin(2 * PI * 997 * frame / 48_000)).toFloat()
            putFloat(value).putFloat(value)
        }
        flip()
    }

    /** Hands the tone over in parts, each as a decoder's buffer with its position and limit. */
    private fun writeTone(sink: SampleSink) {
        val part = tone.duplicate()
        for (start in 0 until tone.limit() step 577 * stereo) {
            part.limit(minOf(start + 577 * stereo, tone.limit())).position(start)
            sink.write(part)
        }
    }

    @Test
    fun `a tone has the loudness that the core finds, on any thread`() {
        var loudness: Loudness? = null
        thread {
            loudness = Loudness.measured(48_000, 2) {
                writeTone(it)
                true
            }
        }.join()
        val measured = checkNotNull(loudness)
        // What baander_measure_loudness() answers a program in C++ about the same tone.
        assertEquals(-7.9584980, measured.integratedLufs, 1e-6)
        assertEquals(-7.9587998, measured.samplePeakDbfs, 1e-6)
        assertEquals(-7.9586644, measured.truePeakDbtp, 1e-6)
        assertEquals(48_000 to 2, measured.sampleRate to measured.channels)
    }

    @Test
    fun `media that cannot be read whole or is too short has no loudness`() {
        assertNull(Loudness.measured(48_000, 2) { writeTone(it); false })
        assertNull(Loudness.measured(48_000, 2) { true })
        assertNull(Loudness.measured(0, 2) { writeTone(it); true })
    }

    @Test
    fun `what a source throws reaches who measures`() {
        val broken = thrownBy<ServiceException> { Loudness.measured(48_000, 2) { throw ServiceException("The decoder failed.") } }
        assertEquals("The decoder failed.", broken.message)
        thrownBy<IllegalArgumentException> { Loudness.measured(48_000, 2) { it.write(ByteBuffer.allocate(8)); true } }
    }
}
