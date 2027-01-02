package app.baander.reading

import android.content.ClipboardManager
import android.content.Intent
import android.view.KeyEvent
import androidx.activity.ComponentActivity
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.assertWidthIsAtLeast
import androidx.compose.ui.test.click
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isRoot
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performMouseInput
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.unit.dp
import app.baander.await
import app.baander.awaitGone
import app.baander.barWith
import app.baander.hold
import app.baander.pictureOfTop
import app.baander.press
import app.baander.pressKey
import app.baander.pressTab
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.RuntimeEnvironment
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** What stands at the corners and at the end of the pages: ribbons, the note of a new bookmark, and what follows an issue. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReaderCornersTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val issue = OpenIssue(compose)
    private val core = issue.core
    private val reading = issue.reading

    /** The ribbon of a page, and not the button in the bar. */
    private fun ribbon(label: String) = compose.onAllNodesWithContentDescription(label).onLast()

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun eachOfTwoPagesHasItsOwnRibbon() {
        issue.open("Pages 12 and 13 of 64")
        ribbon("Bookmark page 13").assertWidthIsAtLeast(48.dp).assertHeightIsAtLeast(48.dp).performClick()
        assertEquals("""{"issueId":"harbour-53","page":13}""", core.last("reading.setBookmark"))
        issue.awaitPages("Pages 12 and 13 of 64, page 13 bookmarked")
        assertEquals("The press is not one on the page.", emptyList<String>(), issue.phases())
        assertEquals("For the keys and a screen reader the button in the bar is enough.", 1, compose.onAllNodesWithContentDescription("Bookmark page 12").fetchSemanticsNodes().size)
        ribbon("Remove the bookmark of page 13").performClick()
        issue.awaitPages("Pages 12 and 13 of 64")
        compose.await("The bookmark of page 13 was removed")
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun atRestTheCornerBelongsToThePage() {
        issue.open("Pages 12 and 13 of 64", controlsRest = 3_000)
        val corner = ribbon("Bookmark page 13").fetchSemanticsNode().boundsInRoot.center
        compose.mainClock.advanceTimeBy(4_000)
        compose.waitForIdle()
        issue.pages("Pages 12 and 13 of 64").performTouchInput {
            down(corner)
            up()
        }
        assertEquals(listOf("down", "up"), issue.phases())
        assertEquals(null, core.last("reading.setBookmark"))
    }

    @Test
    fun aNewBookmarkOffersItsNoteAtTheRibbonAndNoNoticeTellsOfIt() {
        issue.open()
        assertEquals("One page has the button in the bar alone.", 1, compose.onAllNodesWithContentDescription("Bookmark page 12").fetchSemanticsNodes().size)
        compose.press("Bookmark page 12")
        compose.await("Add a note")
        compose.onNodeWithText("Page 12 is bookmarked").assertDoesNotExist()
        val offer = compose.onNodeWithText("Add a note").getUnclippedBoundsInRoot()
        assertTrue("$offer", offer.top >= compose.barWith("Back").getUnclippedBoundsInRoot().bottom && offer.right < 412.dp - 32.dp)
        compose.press("Add a note")
        compose.onNodeWithContentDescription("Note").performTextInput("Show this to Ghita")
        compose.press("Save")
        assertEquals("""{"issueId":"harbour-53","page":12,"note":"Show this to Ghita"}""", core.last("reading.setBookmark"))
    }

    @Test
    fun aBookmarkThatIsSetAgainTakesTheNoticeOfItsRemovalAway() {
        issue.open()
        compose.press("Bookmark page 12")
        compose.await("Add a note")
        compose.press("Remove the bookmark of page 12")
        compose.await("The bookmark of page 12 was removed")
        compose.press("Bookmark page 12")
        compose.await("Add a note")
        compose.onNodeWithText("The bookmark of page 12 was removed").assertDoesNotExist()
    }

    @Test
    fun theOfferWaitsForAMouseOnItAndGoesAfterAWhile() {
        issue.open()
        compose.press("Bookmark page 12")
        compose.await("Add a note")
        compose.onNodeWithText("Add a note").performMouseInput { moveTo(center) }
        compose.mainClock.advanceTimeBy(20_000)
        assertEquals(null, core.last("reading.endNoteOffer"))
        issue.pages("Page 12 of 64, bookmarked").performMouseInput { moveTo(center) }
        compose.mainClock.advanceTimeBy(2_000)
        compose.awaitGone("Add a note")
        assertEquals("{}", core.last("reading.endNoteOffer"))
    }

    @Test
    fun aNoteShowsThePassageThatItIsAbout() {
        issue.open()
        reading.select(12, 0..2)
        compose.press("Note")
        compose.onNodeWithText(SampleReading.textOf(12, 0..2)).assertIsDisplayed()
        compose.press("Cancel")
        compose.awaitGone("Cancel")
        compose.press("Bookmark page 12")
        compose.press("Add a note")
        compose.onNodeWithText(SampleReading.textOf(12, 0..2)).assertDoesNotExist()
    }

    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun aMouseThatRestsOnARibbonKeepsTheBarsThere() {
        issue.open("Pages 12 and 13 of 64", controlsRest = 3_000)
        ribbon("Bookmark page 13").performMouseInput { moveTo(center) }
        // Compose tells of a resting mouse again after a new layout, which would be a movement at the upper edge for the core.
        core.answer("reader.pointer") { """{"wakes":false,"near":"","corner":null}""" }
        repeat(3) {
            compose.mainClock.advanceTimeBy(3_500)
            compose.waitForIdle()
            assertTrue("They have gone after ${it + 1} rests: ${core.calls.takeLast(5)}", issue.isThere("Pages and bookmarks"))
        }
        issue.pages("Pages 12 and 13 of 64").performMouseInput { moveTo(center) }
        compose.mainClock.advanceTimeBy(3_500)
        compose.waitUntil("the bars are away", 10_000) { !issue.isThere("Pages and bookmarks") }
    }

    /** What is drawn where the ribbon of this page hangs, without the edge of its button, which shows the focus. */
    private fun cornerOf(label: String): List<Int> {
        compose.waitForIdle()
        val place = ribbon(label).fetchSemanticsNode().boundsInRoot
        val picture = compose.pictureOfTop()
        return (place.top.toInt() + 6..place.top.toInt() + 32).flatMap { y -> (place.left.toInt() + 12..place.right.toInt() - 12).map { picture.getPixel(it, y) } }
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun theOutlineOfANewBookmarkIsForAMouseNearTheCornerOfThePage() {
        issue.open("Pages 12 and 13 of 64")
        val free = cornerOf("Bookmark page 13")
        val pages = issue.pages("Pages 12 and 13 of 64")
        val button = ribbon("Bookmark page 13").fetchSemanticsNode().boundsInRoot
        // 12 dp beside the ribbon is the edge of the page, and below the bar is its top.
        val corner = Offset(button.center.x + 22, button.top)
        fun nearBy(way: Offset): List<Int> {
            pages.performMouseInput { moveTo(corner + way) }
            return cornerOf("Bookmark page 13")
        }
        assertEquals("It is too far away.", free, nearBy(Offset(-88f, 66f)))
        val told = """"corners":[{"page":12,"x":${1280 - corner.x},"y":${corner.y}},{"page":13,"x":${corner.x},"y":${corner.y}}]"""
        assertTrue(core.last("reader.pointer")!!, told in core.last("reader.pointer")!!)
        val outlined = nearBy(Offset(-72f, 54f))
        assertNotEquals(free, outlined)
        assertEquals(free, nearBy(Offset(-88f, 66f)))
        assertEquals("It is on the button.", outlined, nearBy(Offset(-22f, 24f)))

        ribbon("Bookmark page 13").performClick()
        issue.awaitPages("Pages 12 and 13 of 64, page 13 bookmarked")
        val set = cornerOf("Remove the bookmark of page 13")
        issue.pages("Pages 12 and 13 of 64, page 13 bookmarked").performMouseInput { moveTo(center) }
        assertEquals("A ribbon that is set is always there.", set, cornerOf("Remove the bookmark of page 13"))
        assertNotEquals(free, set)
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun theHelpOfAPairNamesTheCorners() {
        issue.open("Pages 12 and 13 of 64")
        compose.press("View")
        compose.onNodeWithText("Help").performScrollTo()
        compose.press("Help")
        assertEquals("""{"kind":"magazine","twoPages":true}""", core.last("reader.gestures"))
        compose.onNodeWithText("Tap the upper corner of a page").performScrollTo().assertIsDisplayed()
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun aFingerPressesTheRibbonOfThePageInTheBarToo() {
        issue.open("Pages 12 and 13 of 64")
        val other = ribbon("Bookmark page 13").fetchSemanticsNode().boundsInRoot.center
        val width = compose.activity.window.decorView.width
        compose.onAllNodes(isRoot()).onFirst().performTouchInput { click(other.copy(x = width - other.x)) }
        assertEquals("""{"issueId":"harbour-53","page":12}""", core.last("reading.setBookmark"))
    }

    @Test
    fun aRibbonWithWritingOpensItsNoteAndRemovesNothing() {
        reading.bookmarks.getValue("harbour-53")[12] = "Show this to Ove"
        issue.open("Page 12 of 64, bookmarked")
        compose.press("Edit the note of page 12")
        compose.onNodeWithContentDescription("Note").assertTextContains("Show this to Ove")
        assertEquals(null, core.last("reading.removeMark"))
        compose.press("Cancel")
        compose.awaitGone("Save")
        compose.press("Edit the note of page 12")
        compose.press("Remove the bookmark")
        compose.awaitGone("Save")
        assertEquals("""{"issueId":"harbour-53","page":12,"note":"Show this to Ove"}""", core.last("reading.removeMark"))
        compose.await("The bookmark of page 12 was removed")
    }

    @Test
    fun wordsThatWereNotSavedAreThereTheNextTimeUntilSomebodyDiscardsThem() {
        issue.open()
        val field = compose.onNodeWithContentDescription("Note")
        fun write() {
            compose.press("Pages and bookmarks")
            compose.press("Bookmarks")
            compose.hold("Bookmark, page 9")
            compose.press("Add a note")
        }
        write()
        compose.onNodeWithText("These words are not saved yet.").assertDoesNotExist()
        field.performTextInput("For Ghita")
        for (leave in listOf({ compose.pressKey(KeyEvent.KEYCODE_ESCAPE) }, { compose.press("Cancel") })) {
            leave()
            compose.awaitGone("Save")
            assertEquals("Nothing is sent.", null, core.last("reading.setBookmark"))
            back()
            write()
            field.assertTextContains("For Ghita")
            compose.onNodeWithText("These words are not saved yet.").assertIsDisplayed()
        }
        compose.press("Discard them")
        field.assert(hasText("For Ghita").not())
        compose.onNodeWithText("These words are not saved yet.").assertDoesNotExist()
        compose.press("Cancel")
        back()
        write()
        field.assert(hasText("For Ghita").not())
    }

    @Test
    fun allMarksCanBeCopiedAndGivenToAnotherApp() {
        issue.open()
        compose.press("Pages and bookmarks")
        compose.press("Bookmarks")
        compose.press("Copy all")
        val copied = compose.activity.getSystemService(ClipboardManager::class.java).primaryClip?.getItemAt(0)?.text
        assertEquals("Harbour Weekly, 31 December 2026\n\nPage 9", "$copied")
        compose.press("Share")
        val started = shadowOf(RuntimeEnvironment.getApplication()).nextStartedActivity ?: shadowOf(compose.activity).nextStartedActivity
        val sent = started.getParcelableExtra(Intent.EXTRA_INTENT, Intent::class.java)!!
        assertEquals("text/plain" to "$copied", sent.type to sent.getStringExtra(Intent.EXTRA_TEXT))
    }

    @Test
    fun aHighlightInTheListLeadsToItsPlaceOnThePage() {
        reading.highlight(48, "green", 0..2)
        issue.open()
        compose.press("Pages and bookmarks")
        compose.press("Bookmarks")
        compose.press("Green highlight, page 48, ${SampleReading.textOf(48, 0..2)}")
        assertEquals("""{"page":48,"markId":"highlight-48-0"}""", core.last("reading.goTo"))
        compose.press("Pages and bookmarks")
        compose.press("Bookmark, page 9")
        assertEquals("""{"page":9}""", core.last("reading.goTo"))
    }

    @Test
    fun theLastPageOfTheNewestIssueSaysSoAndLeadsToAllOfThem() {
        reading.pages.clear()
        reading.pages["harbour-1"] = 64
        core.changed()
        issue.open("Page 64 of 64")
        compose.onNodeWithText("This is the newest issue.").assertIsDisplayed()
        compose.press("All issues")
        compose.await("5 issues, 4 unread")
        compose.waitUntil("the reader is closed", 10_000) { core.following.none { it.startsWith("reading.reader ") } }
    }

    @Test
    fun aTitleGoesOnWhereTheMemberStopped() {
        compose.setContent { issue.app.Content() }
        compose.press("Reading")
        compose.pressTab("All titles")
        compose.press("Harbour Weekly")
        compose.press("Continue 31 December 2026, page 12")
        issue.awaitPages("Page 12 of 64")
    }

    @Test
    fun aTitleThatNobodyHasBegunOffersNothingToGoOnWith() {
        reading.pages.clear()
        compose.setContent { issue.app.Content() }
        compose.press("Reading")
        compose.pressTab("All titles")
        compose.press("Harbour Weekly")
        compose.await("5 issues")
        assertEquals(0, compose.onAllNodesWithContentDescription("Continue").fetchSemanticsNodes().size)
        assertTrue(core.following.any { it.startsWith("reading.begunIssue ") && "\"startedCount\":0" in it })
    }

    @Test
    fun aPlaceThatTheServerDoesNotTakeIsToldAtTheLowerBar() {
        issue.open()
        reading.placeProblem = "Your place could not be saved yet."
        core.changed()
        compose.await("Your place could not be saved yet.")
        val line = compose.onNodeWithText("Your place could not be saved yet.").getUnclippedBoundsInRoot()
        assertEquals(compose.barWith("Page number").getUnclippedBoundsInRoot().top.value, line.bottom.value, 1f)
        reading.placeProblem = ""
        core.changed()
        compose.awaitGone("Your place could not be saved yet.")
    }
}
