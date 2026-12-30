package app.baander

import androidx.activity.ComponentActivity
import androidx.compose.ui.MotionDurationScale
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import app.baander.playing.SamplePlaying
import app.baander.playing.SamplePlaying.serveLyrics
import app.baander.playing.SamplePlaying.showSong
import app.baander.viewing.SampleFilm
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** A person has turned the animations of Android off. Everything is at its new place at once, and nothing is missing. */
@RunWith(RobolectricTestRunner::class)
class WithoutMotionTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>(object : MotionDurationScale { override val scaleFactor = 0f })

    private val app = TestApp().also(SampleLibrary::into)
    private val core = app.core

    private val film = SampleFilm(core)

    private fun open() {
        core.showSong()
        core.serveLyrics()
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.awaitPictures(app.grethe.covers)
    }

    /** The [change] is seen as one jump, or as a few when a page and its focus or picture come in turn, and not as a way there. */
    private fun atOnce(change: () -> Unit) {
        compose.mainClock.autoAdvance = false
        val seen = mutableListOf(compose.pictureOfTop())
        change()
        repeat(FRAMES) {
            compose.mainClock.advanceTimeByFrame()
            val now = compose.pictureOfTop()
            if (!now.sameAs(seen.last())) seen += now
        }
        assertTrue("${seen.size} pictures", seen.size <= JUMPS + 1)
        compose.mainClock.autoAdvance = true
        compose.waitForIdle()
        compose.awaitPictures(app.grethe.covers)
    }

    private fun click(label: String) = compose.onAllNodes((hasText(label) or hasContentDescription(label)) and hasClickAction()).onFirst().performClick().let {}
    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }

    @Test
    @Config(qualifiers = "w412dp-h892dp-port-mdpi")
    fun nothingMovesOnAPhone() {
        open()
        compose.pressTab("Albums")
        compose.awaitPictures(app.grethe.covers)
        atOnce { click("Brushes on Slate") }
        compose.onNodeWithText("Poul’s Waltz").assertIsDisplayed()
        atOnce { back() }
        compose.onNodeWithText("Ferry Hours").assertIsDisplayed()
        atOnce { compose.onNode(SamplePlaying.strip).performClick() }
        compose.onNodeWithText("From Glass Harbour").assertIsDisplayed()
        atOnce { click("Lyrics") }
        atOnce { core.show("playback.position", """{"position":105}""") }
        compose.onNodeWithText("And set it sailing past the harbour men").assertIsDisplayed()
        atOnce { click("Close") }
        assertEquals(0, compose.onAllNodes(hasText("From Glass Harbour")).fetchSemanticsNodes().size)
        compose.press("Settings")
        atOnce { click("Loudness normalization") }
        atOnce { click("Appearance") }
        compose.onNodeWithText("Follow the system").assertIsDisplayed()
    }

    @Test
    @Config(qualifiers = "w892dp-h412dp-land-mdpi")
    fun theControlsOfAFilmComeAndGoAtOnce() {
        open()
        film.tell()
        compose.await("A Light on Skerry Nine")
        compose.awaitPictures(app.grethe.covers)
        atOnce { click("A Light on Skerry Nine") }
        assertEquals(0, compose.onAllNodes(hasContentDescription("Pause")).fetchSemanticsNodes().size)
        atOnce { click("A Light on Skerry Nine") }
        compose.onNode(hasContentDescription("Pause")).assertIsDisplayed()
    }

    @Test
    @Config(qualifiers = "w800dp-h1280dp-port-mdpi")
    fun nothingMovesOnATablet() {
        open()
        atOnce { click("Queue") }
        compose.onNodeWithText("From Glass Harbour").assertIsDisplayed()
        atOnce { click("Queue") }
        compose.press("Playlists")
        atOnce { click("New playlist") }
        compose.onNodeWithText("Create").assertIsDisplayed()
    }

    @Test
    @Config(qualifiers = "w412dp-h892dp-port-mdpi")
    fun aScreenReaderHearsANoticeOnce() {
        open()
        compose.pressTab("Playlists")
        compose.press("Sunday, slowly")
        compose.hold("Antenna Hill")
        compose.mainClock.autoAdvance = false
        click("Remove from this playlist")
        val heard = mutableListOf<Pair<Int, String>>()
        repeat(200) {
            compose.mainClock.advanceTimeByFrame()
            val now = compose.onAllNodes(SemanticsMatcher.keyIsDefined(SemanticsProperties.LiveRegion)).fetchSemanticsNodes()
            assertTrue("$now", now.size <= 1)
            now.mapTo(heard) { node -> node.id to compose.onAllNodes(hasText("Song removed.")).fetchSemanticsNodes().joinToString { it.config.getOrNull(SemanticsProperties.Text).orEmpty().joinToString() } }
        }
        assertEquals("$heard", 1, heard.distinct().size)
    }

    private companion object {
        /** More than twice as long as the longest animation takes. An animation of 120 milliseconds has seven pictures and more. */
        const val FRAMES = 20
        const val JUMPS = 3
    }
}
