package app.baander.playback

import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.PlayerItem.Source
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** What needs decoders and an output that takes its time. */
@RunWith(AndroidJUnit4::class)
class PauseAndJumpTest {
    @get:Rule
    internal val player = PlayerRule()

    private fun open(name: String, paused: Boolean = false) = Told().also { told ->
        player.order {
            open(song(1), paused, told)
            arrives(1, asset(name))
        }
    }

    @Test
    fun aSongThatIsOpenedPausedStandsAtItsStart() {
        val told = open("first.flac", paused = true)
        until("the start") { "settled" in told.all }
        Thread.sleep(400)
        assertEquals(0.0, player.position(1), 0.0)
        player.order { setPaused(1, false) }
        until("the sound") { told.positions.any { it > 0.3 } }
        player.order { setPaused(1, true) }
        val place = player.position(1)
        Thread.sleep(400)
        assertEquals(place, player.position(1), 0.05)
    }

    @Test
    fun aJumpToSoundThatIsThereWaitsForNothing() {
        open("long.opus")
        val told = player.open(song(2, Source.Buffer(1)))
        until("all of it") { "settled" in told.all && player.order { exo.bufferedPosition } > 19_000 }
        player.order { seek(2, 10.0) }
        until("the jump") { told.all.count { it == "settled" } == 2 }
        assertEquals(10.0, player.position(2), 0.5)
        assertFalse(told.all.toString(), "waits" in told.all)
    }

    /** Such a file has no list of places, so the player reckons with its size. */
    @Test
    fun aJumpInBareAacLandsNearItsPlace() {
        val told = open("rising.aac")
        until("the start") { "settled" in told.all }
        player.order { seek(1, 6.0) }
        until("the jump") { told.all.count { it == "settled" } == 2 }
        // The pitch begins at 400 Hz and rises by 20 Hz in a second.
        assertEquals(520.0, player.recording.pitchAfterJump(), 15.0)
    }

    @Test
    fun theSoundStagesKnowWhichSongTheyGet() {
        open("first.flac")
        player.append(song(2))
        player.order { arrives(2, asset("second.flac")) }
        until("the end of both") { player.recording.samplesOf(2).size == 52_919 }
        assertEquals(57_331, player.recording.samplesOf(1).size)
    }
}
