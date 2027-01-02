package app.baander.reading

import android.view.KeyEvent
import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performImeAction
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import app.baander.await
import app.baander.awaitGone
import app.baander.barWith
import app.baander.openSearch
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

/** A search in an open issue that leads on from its list. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReaderFindsTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val issue = OpenIssue(compose)
    private val core = issue.core
    private val field get() = compose.onNodeWithContentDescription("Words on the pages")

    private fun find(words: String) {
        field.performTextInput(words)
        compose.press("Search the pages")
    }

    @Test
    fun onAPhoneTheStripLeadsToTheNextFindWithoutTheList() {
        issue.open()
        compose.openSearch()
        find("harbour")
        compose.press("Page 22")
        issue.awaitPages("Page 22 of 64")
        assertEquals("""{"page":22}""", core.last("reading.goToFind"))
        assertFalse("The list is away.", issue.isThere("Words on the pages"))
        compose.onNodeWithText("4 of 8 pages").assertIsDisplayed()
        val strip = compose.onNodeWithContentDescription("Next find").getUnclippedBoundsInRoot()
        assertTrue("on the bar", strip.bottom <= compose.barWith("Page number").getUnclippedBoundsInRoot().top)
        compose.press("Next find")
        issue.awaitPages("Page 40 of 64")
        compose.press("Previous find")
        issue.awaitPages("Page 22 of 64")
        compose.press("Back to page 12")
        issue.awaitPages("Page 12 of 64")
        compose.press("End the search")
        compose.awaitGone("4 of 8 pages")
        assertEquals("""{"q":""}""", core.last("reading.find"))
    }

    @Test
    fun atTheLastFindTheKeysStayInTheStrip() {
        issue.reading.pages["harbour-53"] = 50
        issue.open("Page 50 of 64")
        compose.openSearch()
        find("harbour")
        compose.press("Page 50")
        compose.pressKey(KeyEvent.KEYCODE_F3)
        issue.awaitPages("Page 63 of 64")
        compose.onNodeWithContentDescription("Next find").assertIsNotEnabled()
        compose.pressKey(KeyEvent.KEYCODE_F3, isShift = true)
        issue.awaitPages("Page 50 of 64")
    }

    @Test
    fun theKeysOpenTheSearchStepThroughItAndEndIt() {
        issue.open()
        compose.runOnIdle {
            for (action in listOf(KeyEvent.ACTION_DOWN, KeyEvent.ACTION_UP)) {
                compose.activity.window.decorView.dispatchKeyEvent(KeyEvent(0, 0, action, KeyEvent.KEYCODE_F, 0, KeyEvent.META_CTRL_ON or KeyEvent.META_CTRL_LEFT_ON))
            }
        }
        compose.waitForIdle()
        field.assertIsFocused()
        field.performTextInput("harbour")
        field.performImeAction()
        compose.await("8 pages")
        // The same words again lead to the first find in sight, and the panel makes room for it.
        field.performImeAction()
        compose.awaitGone("8 pages")
        compose.onNodeWithText("2 of 8 pages").assertIsDisplayed()
        compose.pressKey(KeyEvent.KEYCODE_ESCAPE)
        compose.awaitGone("2 of 8 pages")
        assertTrue("The issue stays open.", issue.isThere("Page 12 of 64"))
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun inAWideWindowTheStripStandsInTheLowerBar() {
        issue.open("Pages 12 and 13 of 64")
        compose.press("Search this issue")
        find("harbour")
        compose.onNodeWithText("Previous find").assertDoesNotExist()
        compose.barWith("Page number").getUnclippedBoundsInRoot().let { bar ->
            val strip = compose.onNodeWithContentDescription("Next find").getUnclippedBoundsInRoot()
            assertTrue("$strip in $bar", strip.top >= bar.top && strip.bottom <= bar.bottom)
        }
    }

    @Test
    fun withoutWordsTheLastSearchesStandThereAndCanBeForgotten() {
        issue.open()
        compose.openSearch()
        compose.await("Last searches")
        compose.press("harbour")
        compose.await("8 pages")
        field.assertTextContains("harbour")
        field.performTextClearance()
        compose.await("Last searches")
        assertEquals("The marks go from the pages.", """{"q":""}""", core.last("reading.find"))
        compose.press("Forget these searches")
        compose.awaitGone("Last searches")
        assertEquals("{}", core.last("reader.forgetSearches"))
    }

    @Test
    fun selectedWordsAreLookedForInTheIssue() {
        issue.open()
        issue.reading.select(12, 0..0)
        compose.waitUntil("the bar", 10_000) { issue.isThere("Copy") }
        val words = SampleReading.textOf(12, 0..0)
        compose.press("Search this issue")
        assertEquals("{}", core.last("reading.findSelected"))
        field.assertTextContains(words)
        assertFalse("Nothing stays selected.", issue.isThere("Copy"))
    }
}
