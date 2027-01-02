package app.baander.reading

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextInput
import androidx.lifecycle.SavedStateHandle
import app.baander.TestApp
import app.baander.await
import app.baander.openSearch
import app.baander.press
import app.baander.pressTab
import app.baander.readOn
import app.baander.turnOnScreenReader
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Android has ended the app and kept what the pages have saved. The issue and the list of a title come back as they were. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReadingRestorationTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val android = StateRestorationTester(compose)
    private var app = TestApp()
    private var reading = SampleReading(app.core).also { it.into(app) }

    private fun openReading() {
        compose.activity.turnOnScreenReader()
        android.setContent { app.Content() }
        compose.await("Recently played")
        compose.press("Reading")
    }

    private fun returnInANewProcess(prepare: SampleReading.() -> Unit = {}) {
        val saved = app.keptByAndroid()
        app = TestApp().also { it.saved = SavedStateHandle.createHandle(saved, null) }
        reading = SampleReading(app.core).also { it.into(app) }.apply(prepare)
        app.core.beSlow()
        android.emulateSavedInstanceStateRestore()
        for (name in app.core.slow) {
            app.core.arrive(name)
            compose.waitForIdle()
        }
    }

    private fun awaitPages(shown: String) =
        compose.waitUntil(shown, 10_000) { compose.onAllNodesWithContentDescription(shown).fetchSemanticsNodes().isNotEmpty() }

    @Test
    fun theWordsInTheListOfBookmarksComeBack() {
        openReading()
        compose.pressTab("Bookmarks")
        compose.onNode(hasSetTextAction()).performTextInput("ferry")
        compose.waitUntil("the search", 10_000) { app.core.following.any { it.startsWith("reading.allMarks ") && "ferry" in it } }
        returnInANewProcess()
        compose.onNode(hasSetTextAction()).assertTextContains("ferry")
        compose.waitUntil("the search again", 10_000) { app.core.following.any { it.startsWith("reading.allMarks ") && "ferry" in it } }
    }

    private fun readToPage14() {
        openReading()
        compose.press("Harbour Weekly")
        awaitPages("Page 12 of 64")
        repeat(2) { compose.readOn() }
        awaitPages("Page 14 of 64")
    }

    @Test
    fun anIssueOpensAtThePageThatTheServerHasNotHeardOf() {
        readToPage14()
        returnInANewProcess()
        awaitPages("Page 14 of 64")
        assertEquals("The member stands there, and has not only looked at it.", """{"page":14,"jump":false}""", app.core.last("reading.goTo"))
        compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }
        compose.await("Continue reading")
    }

    @Test
    fun aPageThatWasOnlyLookedAtIsLookedAtAgain() {
        readToPage14()
        compose.press("Pages and bookmarks")
        compose.press("Page 16")
        compose.await("Back to page 14")
        returnInANewProcess { pages["harbour-53"] = 14 }
        awaitPages("Page 16 of 64")
        assertEquals("""{"page":16,"jump":true}""", app.core.last("reading.goTo"))
        compose.press("Back to page 14")
        awaitPages("Page 14 of 64")
    }

    @Test
    fun thePanelComesBackWithItsPart() {
        openReading()
        compose.press("Harbour Weekly")
        compose.press("Pages and bookmarks")
        compose.press("Bookmarks")
        returnInANewProcess()
        compose.await("page 48")
        compose.onNode(hasText("Bookmarks") and isSelectable()).assertIsSelected()
    }

    @Test
    fun aComicDoesNotComeBackWithASearch() {
        openReading()
        compose.press("Harbour Weekly")
        compose.openSearch()
        compose.onNode(hasText("Search") and isSelectable()).assertIsSelected()
        returnInANewProcess { offersSearch = false }
        awaitPages("Page 12 of 64")
        compose.onNode(isSelectable()).assertDoesNotExist()
        compose.press("Pages and bookmarks")
        compose.onNode(hasText("Pages") and isSelectable()).assertIsSelected()
    }

    @Test
    fun anIssueThatWasReadOnElsewhereMeanwhileGoesOnFromThere() {
        readToPage14()
        returnInANewProcess {
            pages["harbour-53"] = 40
            updatedAt = "2099-01-01T00:00:00+00:00"
        }
        awaitPages("Page 40 of 64")
        assertEquals(null, app.core.last("reading.goTo"))
    }

    private fun openFoundPage13() {
        openReading()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("harbour")
        compose.press("Search the pages")
        compose.press("Page 13")
        awaitPages("Page 13 of 64")
    }

    /** What the core was asked to open last. */
    private fun opened() = app.core.following.last { it.startsWith("reading.reader ") }

    @Test
    fun anIssueThatWasOnlyLookedAtOpensAtTheFoundPageAgain() {
        openFoundPage13()
        returnInANewProcess()
        awaitPages("Page 13 of 64")
        assertTrue(opened(), """"page":13""" in opened())
        assertEquals("It is no page that the member has turned to.", null, app.core.last("reading.goTo"))

        compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }
        compose.await("4 pages in 2 issues")
        compose.onNodeWithContentDescription("Words on the pages").assertTextContains("harbour")
    }

    @Test
    fun anIssueThatWasReadOnFromTheFoundPageDoesNotComeBackToThat() {
        openFoundPage13()
        compose.readOn()
        awaitPages("Page 14 of 64")
        returnInANewProcess()
        awaitPages("Page 14 of 64")
        assertTrue(opened(), """"page":""" !in opened())
    }

    @Test
    fun theSearchInAnIssueComesBackWithItsWords() {
        openReading()
        compose.press("Harbour Weekly")
        compose.openSearch()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("harbour")
        compose.press("Search the pages")
        compose.await("8 pages")
        returnInANewProcess()
        compose.await("8 pages")
        assertEquals("""{"q":"harbour"}""", app.core.last("reading.find"))
    }

    @Test
    fun theIssuesOfATitleComeBackWhereTheyWereScrolledTo() {
        val manyIssues: SampleReading.() -> Unit = { serveManyIssues() }
        reading.manyIssues()
        openReading()
        compose.pressTab("All titles")
        compose.press("Harbour Weekly")
        compose.await("Issue 0")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(242)
        compose.await("Issue 240")
        returnInANewProcess(manyIssues)
        compose.await("Issue 240")
        compose.onNodeWithText("Issue 240").assertIsDisplayed()
    }
}
