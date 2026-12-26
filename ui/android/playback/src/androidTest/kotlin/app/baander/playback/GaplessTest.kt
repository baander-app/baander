package app.baander.playback

import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.PlayerItem.Source
import kotlin.math.PI
import kotlin.math.abs
import kotlin.math.sin
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** Plays two songs one after the other that scripts/make-test-songs.sh has cut from one tone. */
@RunWith(AndroidJUnit4::class)
class GaplessTest {
    @get:Rule
    internal val player = PlayerRule()

    @get:Rule
    internal val files = FileServer()

    @Test
    fun flac() = join("flac", 44_100, tolerance = 0.001f)

    @Test
    fun mp3() = join("mp3", 44_100)

    @Test
    fun aac() = join("m4a", 44_100)

    @Test
    fun oggOpus() = join("opus", 48_000)

    /** As the server converts a song, so that nobody knows its length when it begins. */
    @Test
    fun oggOpusThatStillArrives() = join("opus", 48_000, isConverted = true)

    @Test
    fun oggVorbis() = join("ogg", 44_100)

    /** The two together have to be the tone they are from, sample by sample. */
    private fun join(format: String, rate: Int, tolerance: Float = 0.05f, isConverted: Boolean = false) {
        fun part(id: Long, name: String) = song(id, if (isConverted) Source.Buffer(id) else Source.Address(files.address("$name.$format")))
        val first = Told()
        val second = Told()
        player.order {
            open(part(1, "first"), paused = true, first)
            append(part(2, "second"), second)
            setPaused(1, false)
        }
        if (isConverted) {
            for ((id, name) in listOf(1L to "first", 2L to "second")) {
                val told = if (id == 1L) first else second
                until("the question for the song") { told.buffersAskedFor == 1 }
                player.order { arrives(id, asset("$name.$format")) }
            }
        }
        until("the end of the second song") { second.end != null }
        assertEquals(listOf("started", "rate $rate", "settled", "ended FINISHED"), first.all.distinct())
        assertEquals("The same output goes on, so its rate comes once.", listOf("started", "rate $rate", "settled", "ended FINISHED"), second.all)

        val samples = player.recording.samplesOf()
        assertEquals(rate * 5 / 2, samples.size)
        val worst = samples.indices.maxBy { abs(samples[it] - tone(it, rate)) }
        val difference = abs(samples[worst] - tone(worst, rate))
        assertTrue("Sample $worst differs by $difference. The songs meet at $MEET.", difference < tolerance)
    }

    private fun tone(sample: Int, rate: Int) = (0.5 * sin(2 * PI * 440 * sample / rate)).toFloat()

    private companion object {
        const val MEET = 57_331
    }
}
