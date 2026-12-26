package app.baander.playback

import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.PlayerItem.Source
import java.nio.ByteBuffer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** A song of 20 seconds that arrives while it plays. Its pitch begins at 400 Hz and rises by 20 Hz in a second. */
@RunWith(AndroidJUnit4::class)
class ConvertedSongTest {
    @get:Rule
    internal val player = PlayerRule()
    private val song = asset("long.opus")

    /** Lets this part of the song arrive. */
    private fun arrives(from: Double, to: Double) = player.order {
        val begin = (song.size * from).toInt()
        add(ByteBuffer.wrap(song, begin, (song.size * to).toInt() - begin).slice(), 1)
        if (to == 1.0) end(1, whole = true)
    }

    private fun pitchAt(seconds: Double) = 400 + 20 * seconds

    @Test
    fun playsWhileItGrowsAndWaitsForWhatHasNotArrived() {
        val told = player.open(song(1))
        until("the question for the song") { told.buffersAskedFor == 1 }
        arrives(0.0, 0.15)
        until("the end of what is there") { "waits" in told.all }
        assertTrue(told.all.toString(), told.all.indexOf("started") in 0..<told.all.indexOf("waits"))
        val end = told.positions.last()
        assertTrue(told.positions.toString(), end in 2.0..5.0)
        assertNull("Nobody knows it yet.", told.duration)

        arrives(0.15, 1.0)
        until("the rest") { "goes on" in told.all && told.positions.last() > end }
        until("its duration") { told.duration != null }
        assertEquals(20.0, told.duration ?: 0.0, 0.05)
        assertNull(told.end)
        assertEquals(1, told.buffersAskedFor)
    }

    @Test
    fun aPlaceThatHasNotArrivedIsWaitedFor() {
        player.open(song(1))
        arrives(0.0, 0.3)
        // The core opens the song again for a jump in one that is still being converted.
        val told = player.open(song(2, Source.Buffer(1), start = 12.0))
        arrives(0.3, 0.9)
        Thread.sleep(500)
        assertFalse(told.hasStarted)

        arrives(0.9, 1.0)
        until("the place") { told.positions.any { it > 12.1 } }
        assertEquals(12.0, told.positions.first(), 0.5)
        assertEquals(pitchAt(12.1), player.recording.pitchAfterJump(), 8.0)
    }

    @Test
    fun aJumpInASongThatHasArrivedLandsAtItsPlace() {
        val told = player.open(song(1))
        arrives(0.0, 0.5)
        val next = player.append(song(2))
        player.order { arrives(2, asset("first.opus")) }
        until("the start") { told.hasStarted }
        arrives(0.5, 1.0)
        player.order { seek(1, 17.0) }
        until("the place") { told.all.count { it == "settled" } == 2 }
        assertEquals(17.0, player.position(1), 0.5)
        assertEquals(pitchAt(17.1), player.recording.pitchAfterJump(), 8.0)

        player.order { seek(1, 5.0) }
        until("the way back") { told.all.count { it == "settled" } == 3 }
        assertEquals(pitchAt(5.1), player.recording.pitchAfterJump(), 8.0)

        player.order { seek(1, 19.0) }
        until("the next song") { next.hasStarted }
        assertEquals("ended FINISHED", told.end)
        assertEquals("The server is asked for it once.", 1, told.buffersAskedFor)
    }

    @Test
    fun aSongThatBreaksOffPlaysToThereAndFails() {
        val told = player.open(song(1))
        arrives(0.0, 0.1)
        until("the start") { told.hasStarted }
        player.order { end(1, whole = false) }
        until("the end") { told.end != null }
        assertEquals("ended FAILED", told.end)
        assertTrue(told.all.toString(), told.positions.last() > 1)
    }
}
