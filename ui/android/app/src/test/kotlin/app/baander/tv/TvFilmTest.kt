package app.baander.tv

import android.view.View
import android.view.ViewGroup
import androidx.activity.ComponentActivity
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.lifecycle.Lifecycle
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.viewing.SampleFilm
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** A film on the whole screen of a TV, with a remote. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w960dp-h540dp-land-xhdpi")
class TvFilmTest {
    @get:Rule(order = 0)
    val device = TvDevice()

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<ComponentActivity>()
    private val remote = Remote(compose)
    private val tv by lazy { tvOf(member("Mira", isActive = true)) }
    private val core get() = tv.core
    private val film by lazy { SampleFilm(tv.core) }

    private fun open(): TestApp {
        film
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        return tv
    }

    /** A film plays, and its controls have gone away. */
    private fun play(vararg changes: Pair<String, Any?>) {
        open()
        film.tell(*changes)
        remote.awaitFocus("Pause")
        rest()
    }

    private fun rest() {
        compose.mainClock.advanceTimeBy(5_000)
        remote.awaitFocus(HEADING)
    }

    private fun count(name: String) = core.calls.count { it.startsWith("$name ") }
    private val hasConsole get() = compose.onAllNodes(hasText("Pause") or hasText("Play")).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun aFilmCoversEverythingWithItsNameAndOneConsoleThatGoAwayByThemselves() {
        open()
        film.tell()
        remote.awaitFocus("Pause")
        compose.await(HEADING)
        compose.await("Harbour Watch · ")
        assertEquals("The rail is gone.", 0, compose.onAllNodes(hasText("Settings")).fetchSemanticsNodes().size)
        rest()
        assertFalse(hasConsole)

        film.close()
        remote.awaitFocus("Low Tide Radio")
    }

    @Test
    fun aNoticeGoesWhenItWasReadAndDoesNotComeBackWithTheFilm() {
        val notice = "The subtitles could not be loaded."
        play("notice" to notice)
        compose.await(notice)
        compose.mainClock.advanceTimeBy(9_000)
        compose.awaitGone(notice)
        // A question about the film covers it for a while.
        film.tell("question" to "Glass Harbour stops then.")
        compose.await("Glass Harbour stops then.")
        film.tell("question" to "")
        remote.awaitFocus(HEADING)
        assertEquals(0, compose.onAllNodes(hasText(notice)).fetchSemanticsNodes().size)
    }

    @Test
    fun withoutControlsTheArrowsSeekAndEveryKeyBringsThem() {
        play()
        remote.right()
        assertEquals("""{"position":836.0}""", core.last("playback.seek"))
        remote.awaitFocus("Position")
        // A second press goes on from there, before the core has told of the first.
        remote.right()
        assertEquals("""{"position":846.0}""", core.last("playback.seek"))
        remote.ok()
        assertEquals("OK pauses there too.", 1, count("playback.pause"))
        rest()
        remote.left()
        assertEquals("""{"position":836.0}""", core.last("playback.seek"))
        rest()
        remote.up()
        remote.awaitFocus("Pause")
        assertEquals(1, count("playback.pause"))
        assertEquals(3, count("playback.seek"))
    }

    @Test
    fun okPausesAndPlaysAndBackTakesTheControlsAwayBeforeItLeaves() {
        play()
        remote.ok()
        assertEquals(1, count("playback.pause"))
        film.tell("state" to "paused")
        remote.awaitFocus("Play")
        compose.mainClock.advanceTimeBy(60_000)
        assertTrue("They stay while it is paused.", hasConsole)
        remote.ok()
        assertEquals(1, count("playback.play"))
        film.tell("state" to "playing")
        remote.awaitFocus("Pause")

        remote.back()
        remote.awaitFocus(HEADING)
        assertEquals(0, count("members.leavePlayer"))
        remote.back()
        assertEquals(1, count("members.leavePlayer"))
    }

    @Test
    fun okThatIsHeldPausesOnce() {
        play()
        remote.holdOk()
        assertEquals(1, count("playback.pause") + count("playback.play"))
    }

    @Test
    fun aPauseFromAPhoneShowsWhereTheFilmStands() {
        play()
        film.tell("state" to "paused")
        remote.awaitFocus("Play")
    }

    @Test
    fun anIntroIsSkippedWithOneKeyAndTheArrowsStillSeek() {
        play()
        film.tell("canSkipIntro" to true)
        remote.awaitFocus("Skip intro")
        assertFalse(hasConsole)
        remote.ok()
        assertEquals(1, count("video.skipIntro"))
        assertEquals(0, count("playback.pause"))
        remote.right()
        assertEquals(1, count("playback.seek"))
        // Among the controls the way to it leads up.
        remote.up()
        remote.awaitFocus("Skip intro")
        film.tell("canSkipIntro" to false)
        compose.awaitGone("Skip intro")
        remote.focused
    }

    @Test
    fun theNextEpisodeCountsDownAndCanBeRefused() {
        play()
        film.tell("nextEpisode" to """{"title":"Slack Water","seconds":9}""")
        remote.awaitFocus("Cancel")
        compose.await("Up next: Slack Water")
        film.tell("nextEpisode" to """{"title":"Slack Water","seconds":8}""", "state" to "ended")
        compose.await("Starts in 8 s")
        remote.awaitFocus("Cancel")
        remote.ok()
        assertEquals(1, count("video.cancelCountdown"))
        film.tell("nextEpisode" to null)
        compose.awaitGone("Cancel")
        assertTrue("The controls stay at the end of the film, and one of them has the focus: ${remote.focused}", hasConsole)
    }

    @Test
    fun theConsoleHasTheNextEpisodeTheSoundTheSubtitlesAndTheQuality() {
        play()
        remote.down()
        remote.awaitFocus("Pause")
        remote.right()
        assertEquals("Previous episode", remote.focused)
        remote.right()
        assertEquals("Next episode", remote.focused)
        remote.ok()
        assertTrue(core.last("video.open").orEmpty(), core.last("video.open").orEmpty().contains(""""titleId":"s1-e4""""))

        remote.right()
        assertEquals("Sound and subtitles", remote.focused)
        remote.ok()
        remote.awaitFocus("Dansk · DAN")
        remote.down()
        remote.ok()
        assertEquals("""{"key":"a2"}""", core.last("video.selectAudio"))
        remote.down()
        assertEquals("Off", remote.focused)
        remote.ok()
        assertEquals("""{"key":""}""", core.last("video.selectSubtitle"))
        compose.mainClock.advanceTimeBy(60_000)
        compose.await("Sound and subtitles")
        remote.left()
        assertEquals("The film behind the panel is out of reach.", "Off", remote.focused)
        remote.back()
        remote.awaitFocus("Sound and subtitles")

        remote.right()
        remote.ok()
        remote.awaitFocus("Auto")
        remote.down()
        remote.ok()
        assertEquals("""{"quality":"1080p"}""", core.last("video.selectQuality"))
        remote.back()
        remote.awaitFocus("Quality")
    }

    @Test
    fun aFilmThatFailsCanBeTriedAgainAndBackLeavesAtOnce() {
        play()
        film.tell("state" to "error", "error" to "The server cannot be reached.")
        remote.awaitFocus("Try again")
        compose.await("The server cannot be reached.")
        remote.ok()
        assertEquals(1, count("video.retry"))
        film.tell("state" to "negotiating", "error" to "")
        remote.awaitFocus("Pause")

        film.tell("state" to "error", "error" to "The server cannot be reached.")
        remote.awaitFocus("Try again")
        remote.back()
        assertEquals(1, count("members.leavePlayer"))
    }

    @Test
    fun aFilmThatWaitsForAYesAsksAndDoesNotSayThatItLoads() {
        play()
        film.tell("question" to "The original uses about 9 GB.", "waiting" to true)
        compose.await("The original uses about 9 GB.")
        compose.mainClock.advanceTimeBy(2_000)
        assertEquals(0, compose.onAllNodes(hasText("Loading…")).fetchSemanticsNodes().size)
        remote.awaitFocus("Not now")
        remote.right()
        remote.ok()
        assertEquals(1, count("video.playAnyway"))
    }

    @Test
    fun theScreenStaysOnOnlyWhileTheFilmPlays() {
        open()
        assertFalse(keepsOn())
        film.tell()
        remote.awaitFocus("Pause")
        assertTrue(keepsOn())
        film.tell("state" to "paused")
        remote.awaitFocus("Play")
        assertFalse(keepsOn())
        film.close()
        remote.awaitFocus("Low Tide Radio")
        core.show("playback", """{"kind":"song","title":"Antenna Hill","playing":true}""")
        compose.waitForIdle()
        assertFalse(keepsOn())
    }

    private fun keepsOn(): Boolean {
        fun any(view: View): Boolean = view.keepScreenOn || view is ViewGroup && (0 until view.childCount).any { any(view.getChildAt(it)) }
        return any(compose.activity.window.decorView)
    }

    /** The core ends the film while the app is hidden. */
    private fun goHomeAndComeBack() {
        compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)
        film.close()
        compose.activityRule.scenario.moveToState(Lifecycle.State.RESUMED)
    }

    @Test
    fun aMovieThatHomeHasEndedShowsItsPageWithResume() {
        open()
        film.movie()
        remote.awaitFocus("Pause")
        goHomeAndComeBack()
        remote.awaitFocus("Resume")
        compose.await("Resume at 47:10")
        remote.back()
        remote.awaitFocus("Low Tide Radio")
    }

    @Test
    fun anEpisodeThatHomeHasEndedShowsThePageOfItsSeries() {
        play()
        goHomeAndComeBack()
        remote.awaitFocus("Resume S01 E04")
    }

    @Test
    fun aFilmThatIsStillThereAfterHomeGoesOnAndEndsWithoutAnotherPage() {
        play("titleKind" to "episode")
        compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)
        film.tell("state" to "paused")
        compose.activityRule.scenario.moveToState(Lifecycle.State.RESUMED)
        remote.awaitFocus("Play")
        film.tell("state" to "playing")
        remote.awaitFocus("Pause")
        film.close()
        remote.awaitFocus("Low Tide Radio")
    }

    private companion object {
        const val HEADING = "A Light on Skerry Nine"
    }
}
