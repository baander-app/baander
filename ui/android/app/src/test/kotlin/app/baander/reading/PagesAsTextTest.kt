package app.baander.reading

import android.view.KeyEvent
import androidx.activity.ComponentActivity
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.click
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeLeft
import androidx.compose.ui.test.swipeUp
import app.baander.await
import app.baander.barWith
import app.baander.design.ReaderMarks
import app.baander.languageOf
import app.baander.openSearch
import app.baander.pictureOfTop
import app.baander.press
import app.baander.pressKey
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The words of an issue in the place of its pages. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class PagesAsTextTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val issue = OpenIssue(compose)
    private val core = issue.core

    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }

    private fun openText() {
        issue.open()
        compose.press("View")
        compose.press("Read as text")
        // Closes the sheet.
        compose.pressKey(KeyEvent.KEYCODE_ESCAPE)
    }

    /** How far the text has moved, in pixels. */
    private fun moved() = compose.onNode(hasContentDescription(" of 64", substring = true)).fetchSemanticsNode().config[SemanticsProperties.VerticalScrollAxisRange].value()

    @Test
    fun theWordsTakeThePlaceOfThePages() {
        openText()
        assertEquals("""{"on":true}""", core.last("reading.readAsText"))
        compose.onNodeWithText("Page 12").assertIsDisplayed()
        compose.onNodeWithText("${SampleReading.headlineOf(12)}.").assertIsDisplayed()
        assertFalse("They have buttons of their own at their end.", compose.onAllNodesWithContentDescription("Next page").fetchSemanticsNodes().isNotEmpty())
        compose.onNodeWithText("Next page").performSemanticsAction(SemanticsActions.OnClick)
        compose.onNodeWithText("Page 13").assertIsDisplayed()
    }

    @Test
    fun aFindHasItsOutlineInTheTextAndAStepBringsItToTheMiddle() {
        issue.open()
        compose.openSearch()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("harbour")
        compose.press("Search the pages")
        compose.press("Close")
        compose.press("View")
        compose.press("Read as text")
        compose.pressKey(KeyEvent.KEYCODE_ESCAPE)
        fun hasOutline() = compose.pictureOfTop().run { (0..<height step 2).any { y -> (0..<width step 2).any { Color(getPixel(it, y)) == ReaderMarks.Light.find } } }
        assertFalse("It stands below the edge of the window.", hasOutline())
        compose.press("Next find")
        assertEquals("""{"step":1}""", core.last("reading.stepFind"))
        compose.waitUntil("the find", 10_000) { moved() > 0 }
        compose.waitForIdle()
        assertTrue(hasOutline())
        val paragraph = compose.onAllNodesWithText("${SampleReading.WORDS}.")[SampleReading.FOUND_IN].getUnclippedBoundsInRoot()
        // What leads to the next find stands on the lower bar.
        val free = compose.barWith("Back").getUnclippedBoundsInRoot().bottom to compose.onNodeWithContentDescription("Next find").getUnclippedBoundsInRoot().top
        // The word is in the first line of its paragraph, which is 29 dp high.
        assertEquals(((free.first + free.second) / 2).value, paragraph.top.value + 14.5f, 2f)
    }

    @Test
    fun aHeadlineIsOneForAScreenReaderToo() {
        openText()
        compose.onNode(hasText("${SampleReading.headlineOf(12)}.") and SemanticsMatcher.keyIsDefined(SemanticsProperties.Heading)).assertIsDisplayed()
        compose.onAllNodes(hasText("${SampleReading.WORDS}.") and SemanticsMatcher.keyIsDefined(SemanticsProperties.Heading)).assertCountEquals(0)
    }

    private fun languageOf(words: String) = compose.onAllNodesWithText(words, substring = true, useUnmergedTree = true).onFirst().fetchSemanticsNode().languageOf(words)

    @Test
    fun theWordsOfADanishIssueAreReadInDanish() {
        issue.reading.language = "da"
        issue.open()
        assertEquals("The page itself.", "da", languageOf(SampleReading.WORDS))
        compose.openSearch()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("harbour")
        compose.press("Search the pages")
        compose.await("8 pages")
        assertEquals("A find.", "da", languageOf("who counts the masts"))
        assertEquals("The app speaks its own language.", "", languageOf("Page 12"))
        compose.press("Close")
        compose.press("View")
        compose.press("Read as text")
        compose.pressKey(KeyEvent.KEYCODE_ESCAPE)
        assertEquals("da", languageOf(SampleReading.WORDS))
        assertEquals("", languageOf("Page 12"))
        issue.reading.language = ""
        core.changed()
        compose.waitUntil("no language", 10_000) { languageOf(SampleReading.WORDS).isEmpty() }
    }

    @Test
    fun aComicHasNoWordsToRead() {
        issue.reading.addTales()
        issue.open("Page 12 of 64, bookmarked", "Sample Tales")
        compose.press("View")
        compose.onNodeWithText("Read as text").assertDoesNotExist()
    }

    @Test
    fun backLeadsFromTheTextToThePageAndThenOutOfTheIssue() {
        openText()
        back()
        assertEquals("""{"key":"escape"}""", core.last("reading.press"))
        issue.awaitPages("Page 12 of 64")
        back()
        compose.await("Continue reading")
    }

    @Test
    fun theKeysMoveTheTextAndTurnAtItsEnd() {
        openText()
        compose.pressKey(KeyEvent.KEYCODE_PAGE_DOWN)
        assertEquals("""{"key":"pageDown","atStart":true,"atEnd":false}""", core.last("reading.press"))
        assertTrue("${moved()}", moved() > 0)
        issue.pages("Page 12 of 64").performTouchInput { repeat(8) { swipeUp(centerY + 250, centerY - 250, durationMillis = 60) } }
        compose.pressKey(KeyEvent.KEYCODE_PAGE_DOWN)
        assertEquals("""{"key":"pageDown","atStart":false,"atEnd":true}""", core.last("reading.press"))
        compose.onNodeWithText("Page 13").assertIsDisplayed()
        assertEquals("Each page begins at its top.", 0f, moved(), 0f)
    }

    @Test
    fun theCoreHearsOfFingersUntilTheTextScrollsWithThem() {
        openText()
        issue.pages("Page 12 of 64").performTouchInput { click(center) }
        assertEquals(listOf("down", "up"), issue.phases())
        compose.waitUntil("the controls are away", 10_000) { !issue.isThere("View") }
        issue.pages("Page 12 of 64").performTouchInput { swipeLeft(durationMillis = 100) }
        assertEquals("A swipe to the side is the core's.", "up", issue.phases().last())
        issue.pages("Page 12 of 64").performTouchInput { swipeUp(centerY + 200, centerY - 200) }
        assertEquals("cancel", issue.phases().last())
        assertTrue(moved() > 0)
        compose.onNodeWithText("Next page").performSemanticsAction(SemanticsActions.OnClick)
        assertEquals("""{"step":1}""", core.last("reading.turn"))
    }

    @Test
    fun theFocusFindsNothingUnderTheBarsAndNothingMovesWhenTheyGo() {
        openText()
        val bar = compose.barWith("Page number").getUnclippedBoundsInRoot()
        compose.onNodeWithText("Next page").performScrollTo()
        assertTrue(compose.onNodeWithText("Next page").getUnclippedBoundsInRoot().bottom <= bar.top)
        val (place, distance) = compose.onNodeWithText("Next page").getUnclippedBoundsInRoot() to moved()
        issue.reading.tap()
        compose.waitUntil("the controls are away", 10_000) { !issue.isThere("View") }
        assertEquals(place to distance, compose.onNodeWithText("Next page").getUnclippedBoundsInRoot() to moved())
    }

    @Test
    fun theTypeOfTheTextHasItsSizesInTheView() {
        openText()
        compose.press("View")
        compose.onNodeWithText("Fit page").assertDoesNotExist()
        compose.press("Larger")
        assertEquals("""{"size":110}""", core.last("books.setView"))
        compose.await("Text size, 110\u00a0%")
    }
}
