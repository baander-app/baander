package app.baander.playing

import android.accessibilityservice.AccessibilityServiceInfo
import android.view.View
import android.view.accessibility.AccessibilityManager
import androidx.activity.ComponentActivity
import androidx.compose.ui.platform.ViewRootForTest
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasAnyAncestor
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.playing.SamplePlaying.NO_ANSWER
import app.baander.playing.SamplePlaying.showGetting
import app.baander.playing.SamplePlaying.showSong
import app.baander.playing.SamplePlaying.strip
import app.baander.press
import app.baander.readingOrder
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** An episode whose file the server gets before it plays, on a phone and on a tablet. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class GettingFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also(SampleLibrary::into)
    private val core = app.core

    private fun open() {
        compose.setContent { app.Content() }
        compose.await("Recently played")
    }

    private fun openPage() {
        compose.onNode(strip).performClick()
        compose.waitForIdle()
        assertTrue(has("Close"))
    }

    private fun has(button: String) = compose.onAllNodesWithContentDescription(button).fetchSemanticsNodes().isNotEmpty()
    private fun count(text: String) = compose.onAllNodes(hasText(text)).fetchSemanticsNodes().size

    /** The file is there, and the episode plays. */
    private fun play() {
        core.show("playback", """{"kind":"spoken","episode":true,"id":"ropes","title":"Ropes","subtitle":"Harbour Talk","playing":true,"duration":2460,"canSeek":true}""")
        core.show("spoken", """{"open":true,"chapters":[],"rate":1,"slowest":0.5,"fastest":3,"skipBack":15,"skipForward":30,"getting":null}""")
    }

    @Test
    fun theStripShowsTheWaitUntilTheEpisodePlays() {
        core.showGetting()
        open()
        compose.onNode(strip).assertTextContains("Ropes").assertTextContains("Getting the episode…")
        compose.onNodeWithContentDescription("Forward 30 seconds").assertIsNotEnabled()
        compose.press("Pause")
        assertEquals("{}", core.last("playback.toggle"))
        core.showGetting(isPlaying = false)
        compose.press("Play")
        assertEquals(2, core.calls.count { it.startsWith("playback.toggle") })
        play()
        compose.awaitGone("Getting the episode…")
        compose.onNode(strip).assertTextContains("Harbour Talk")
    }

    /** Whether Android tells a screen reader of changes in this node. Of a row that merges its texts it reads only what the row says itself. */
    private fun isLive(matcher: SemanticsMatcher): Boolean {
        compose.waitForIdle()
        val node = compose.onNode(matcher).fetchSemanticsNode()
        val info = compose.runOnIdle { (node.root as ViewRootForTest).view.accessibilityNodeProvider.createAccessibilityNodeInfo(node.id) }
        return checkNotNull(info).liveRegion == View.ACCESSIBILITY_LIVE_REGION_POLITE
    }

    private fun turnOnAccessibility() = shadowOf(compose.activity.getSystemService(AccessibilityManager::class.java)).run {
        setEnabledAccessibilityServiceList(listOf(AccessibilityServiceInfo()))
        setEnabled(true)
    }

    private fun checkWhatIsSaid(where: SemanticsMatcher, text: () -> List<String>) {
        assertTrue("The wait has just begun.", isLive(where))
        compose.mainClock.advanceTimeBy(1_100)
        assertFalse(isLive(where))
        val before = text()
        for (percent in listOf(41, 99)) {
            core.showGetting(percent)
            compose.waitUntil { app.grethe.playing.getting?.text?.contains("$percent") == true }
            assertFalse("A percentage is no news.", isLive(where))
            assertEquals(before, text())
        }
        core.showGetting(failure = NO_ANSWER)
        compose.await(NO_ANSWER)
    }

    @Test
    fun aScreenReaderHearsTheWaitAndItsEndAndNoPercentage() {
        turnOnAccessibility()
        core.showGetting()
        open()
        checkWhatIsSaid(strip) { compose.onNode(strip).fetchSemanticsNode().config[SemanticsProperties.Text].map { it.text } }
        assertTrue("The failure is news.", isLive(strip))
        compose.mainClock.advanceTimeBy(1_100)
        assertFalse(isLive(strip))
        // It fails for the same reason again, a moment later.
        core.showGetting(percent = null)
        compose.await("Getting the episode…")
        assertTrue(isLive(strip))
        core.showGetting(failure = NO_ANSWER)
        compose.await(NO_ANSWER)
        assertTrue(isLive(strip))
    }

    @Test
    fun aScreenReaderHearsThemOnThePageToo() {
        turnOnAccessibility()
        core.showGetting()
        open()
        openPage()
        val line = hasText("Getting the episode…") and hasAnyAncestor(SemanticsMatcher.expectValue(SemanticsProperties.PaneTitle, "Now playing"))
        checkWhatIsSaid(line) { compose.onNode(line).fetchSemanticsNode().config[SemanticsProperties.Text].map { it.text } }
    }

    @Test
    fun thePageOfTheWaitHasTheWayToEndIt() {
        core.showGetting()
        open()
        openPage()
        assertTrue("Harbour Talk" in compose.readingOrder())
        for (button in listOf("Speed: 1×", "Sleep timer", "Chapters", "Back to music")) assertFalse(button, has(button))
        compose.onNodeWithContentDescription("Position").assertDoesNotExist()
        core.answer("spoken.stopGetting") {
            core.show("spoken", """{"open":false,"chapters":[],"getting":null}""")
            core.showSong(isPlaying = false)
            "null"
        }
        compose.press("Cancel")
        compose.await("From Glass Harbour")
        assertEquals("{}", core.last("spoken.stopGetting"))
    }

    @Test
    fun aFailureOffersAnotherTryInTheStrip() {
        core.showGetting()
        open()
        core.showGetting(failure = NO_ANSWER)
        compose.await(NO_ANSWER)
        assertEquals("No notice repeats it.", 1, count(NO_ANSWER))
        assertFalse(has("Play") || has("Forward 30 seconds"))
        core.answer("podcasts.tryAgain") {
            core.showGetting(percent = null)
            "null"
        }
        compose.press("Try again")
        assertEquals("{}", core.last("podcasts.tryAgain"))
        compose.awaitGone(NO_ANSWER)
        assertTrue(has("Pause"))
    }

    @Test
    fun aFailureIsPutAwayOnItsPage() {
        core.showGetting(failure = NO_ANSWER)
        open()
        openPage()
        assertEquals(1, count("Cancel") + compose.onAllNodes(hasText("Not now")).fetchSemanticsNodes().size)
        assertFalse(has("Next chapter"))
        compose.press("Not now")
        assertEquals("{}", core.last("spoken.stopGetting"))
        compose.onAllNodes(hasText("Try again")).onLast().performClick()
        compose.waitForIdle()
        assertEquals("{}", core.last("podcasts.tryAgain"))
    }

    @Test
    fun whatAPartyPlaysMeanwhileIsNoWait() {
        core.showGetting()
        core.showSong()
        open()
        compose.onNode(strip).assertTextContains("Glass Harbour")
        assertEquals(0, count("Getting the episode…"))
        openPage()
        assertTrue(has("Shuffle"))
        compose.onNodeWithText("Cancel").assertDoesNotExist()
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun theConsoleOfATabletShowsTheWaitAndTheFailure() {
        core.showGetting()
        open()
        assertEquals(1, count("Getting the episode…"))
        assertFalse(has("Sleep timer") || has("Back to music"))
        compose.press("Cancel")
        assertEquals("{}", core.last("spoken.stopGetting"))
        core.showGetting(failure = NO_ANSWER)
        compose.await(NO_ANSWER)
        assertEquals(0, count("Cancel"))
        assertFalse(has("Play"))
        compose.press("Try again")
        assertEquals("{}", core.last("podcasts.tryAgain"))
        compose.press("Not now")
        assertEquals(2, core.calls.count { it.startsWith("spoken.stopGetting") })
    }
}
