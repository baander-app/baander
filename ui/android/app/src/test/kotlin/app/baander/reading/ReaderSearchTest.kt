package app.baander.reading

import androidx.activity.ComponentActivity
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotFocused
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.click
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelected
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performKeyInput
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.pressKey
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.openSearch
import app.baander.press
import app.baander.turnOnScreenReader
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The search for words in an open issue. */
@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReaderSearchTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core
    private val reading = SampleReading(core).also { it.into(app) }

    private fun isThere(label: String) = compose.onAllNodesWithContentDescription(label).fetchSemanticsNodes().isNotEmpty()
    private fun awaitPages(shown: String) = compose.waitUntil(shown, 10_000) { isThere(shown) }
    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private val field get() = compose.onNodeWithContentDescription("Words on the pages")

    private fun openSearch(shown: String = "Page 12 of 64") {
        compose.activity.turnOnScreenReader()
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.press("Reading")
        compose.press("Harbour Weekly")
        awaitPages(shown)
        compose.openSearch()
    }

    private fun find(words: String) {
        field.performTextInput(words)
        compose.press("Search the pages")
    }

    @Test
    fun onAPhoneTheListCoversThePagesAndTheChosenOneTakesItsPlace() {
        openSearch()
        field.assertIsFocused()
        assertEquals("""{"width":412.0,"height":892.0,"pixelRatio":1.5}""", core.last("reading.resize"))
        find("harbour")
        compose.await("8 pages")
        assertEquals("""{"q":"harbour"}""", core.last("reading.enterSearch"))
        compose.onNode(hasText("Page 12") and hasClickAction()).assertIsSelected()
        compose.press("Page 22")
        awaitPages("Page 22 of 64")
        assertEquals("""{"page":22}""", core.last("reading.goToFind"))
        compose.awaitGone("8 pages")

        // The words and the place in the list stay, and nobody's keyboard covers it.
        compose.openSearch()
        compose.onNodeWithText("8 pages").assertIsDisplayed()
        field.assertTextContains("harbour")
        field.assertIsNotFocused()
        compose.onNode(hasText("Page 22") and hasClickAction()).assertIsSelected()
    }

    @Test
    fun backClosesTheListBeforeItLeavesTheZoomAndTheIssue() {
        openSearch()
        reading.zoomTo(2.0)
        back()
        assertFalse(isThere("Words on the pages"))
        assertEquals(null, core.last("reading.press"))
        back()
        assertEquals("""{"key":"escape"}""", core.last("reading.press"))
        back()
        compose.await("Continue reading")
    }

    @Test
    fun theListStandsWhereItWasWhenItOpensAgainAndOtherWordsBeginAtItsTop() {
        openSearch()
        find("harbour")
        val list = compose.onNode(hasScrollToIndexAction())
        list.performScrollToNode(hasText("Page 63"))
        compose.press("Close")
        compose.openSearch()
        compose.onNodeWithText("Page 63", substring = false).assertIsDisplayed()
        field.performTextClearance()
        find("the harbour")
        compose.waitForIdle()
        compose.onAllNodesWithText("8 pages").onFirst().assertIsDisplayed()
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun onATabletTheListStandsBesideThePagesAndStays() {
        openSearch(shown = "Pages 12 and 13 of 64")
        compose.waitUntil(10_000) { core.last("reading.resize") == """{"width":960.0,"height":800.0,"pixelRatio":1.0}""" }
        find("harbour")
        compose.await("8 pages")
        assertEquals("Both pages are in sight.", 2, compose.onAllNodes(isSelected() and hasText("Page 1", substring = true)).fetchSemanticsNodes().size)
        compose.press("Page 40")
        awaitPages("Pages 40 and 41 of 64")
        compose.onNodeWithText("8 pages").assertIsDisplayed()

        // The keys are those of the field while it has the focus, and those of the pages once one of them is touched.
        field.performTouchInput { click() }
        field.performKeyInput { pressKey(Key.MoveEnd) }
        assertEquals(null, core.last("reading.press"))
        compose.onNodeWithContentDescription("Pages 40 and 41 of 64").performTouchInput { click(center) }
        field.assertIsNotFocused()
        compose.onNodeWithContentDescription("Pages 40 and 41 of 64").performKeyInput { pressKey(Key.MoveEnd) }
        compose.waitUntil(10_000) { core.last("reading.press") == """{"key":"end"}""" }

        compose.press("Search this issue")
        compose.awaitGone("8 pages")
        compose.waitUntil(10_000) { core.last("reading.resize") == """{"width":1280.0,"height":800.0,"pixelRatio":1.0}""" }
    }

    @Test
    fun anIssueWithoutTextSaysSoAndHasNoField() {
        reading.hasText = false
        openSearch()
        compose.await("No words of this issue can be searched so far.")
        assertTrue(compose.onAllNodes(hasSetTextAction()).fetchSemanticsNodes().none { "Words" in "${it.config}" })
        compose.press("Close")
        compose.awaitGone("No words of this issue can be searched so far.")
    }

    @Test
    fun aSearchThatFailedIsMadeAgainWithTheSameWords() {
        reading.isSearchBroken = true
        openSearch()
        find("harbour")
        compose.await("The pages could not be searched.")
        reading.isSearchBroken = false
        compose.press("Try again")
        compose.await("8 pages")
        assertEquals(2, core.calls.count { it == """reading.enterSearch {"q":"harbour"}""" })
    }
}
