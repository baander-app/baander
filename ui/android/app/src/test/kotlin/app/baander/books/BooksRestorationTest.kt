package app.baander.books

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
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

/** Android has ended the app and kept what the pages have saved. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class BooksRestorationTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val android = StateRestorationTester(compose)
    private var app = TestApp()
    private var books = SampleBooks(app.core).also { it.into(app) }

    private fun openReading() {
        compose.activity.turnOnScreenReader()
        android.setContent { books.Content(app) }
        compose.await("Recently played")
        compose.press("Reading")
    }

    private fun returnInANewProcess() {
        val reached = books.pages.toMap()
        val saved = app.keptByAndroid()
        app = TestApp().also { it.saved = SavedStateHandle.createHandle(saved, null) }
        books = SampleBooks(app.core).also { it.into(app) }.apply { pages += reached }
        android.emulateSavedInstanceStateRestore()
    }

    private fun awaitPages(shown: String) =
        compose.waitUntil(shown, 10_000) { compose.onAllNodes(hasContentDescription(shown)).fetchSemanticsNodes().isNotEmpty() }

    private fun opened() = app.core.following.last { it.startsWith("books.reader ") }

    private fun openFoundPlace() {
        openReading()
        compose.pressTab("Bookmarks")
        compose.press("Bookmark, The Road North, 22\u00a0%, There were nine letters on the table. Eight of them were about the lamp, and the ninth was older than the lighthouse.")
        awaitPages("The Road North, 22\u00a0%, bookmarked")
    }

    @Test
    fun aPlaceThatWasOnlyLookedAtIsOpenedAgain() {
        openFoundPlace()
        returnInANewProcess()
        awaitPages("The Road North, 22\u00a0%, bookmarked")
        assertTrue(opened(), """"place":{"section":1,"character":9000}""" in opened())
    }

    @Test
    fun whoeverHasReadOnFromThePlaceDoesNotComeBackToIt() {
        openFoundPlace()
        compose.readOn()
        awaitPages("The Road North, 25\u00a0%")
        books.pages["keeper"] = 10
        returnInANewProcess()
        awaitPages("The Road North, 25\u00a0%")
        assertTrue(opened(), """"place":""" !in opened())
    }

    @Test
    fun theWordsInTheListOfBookmarksComeBack() {
        openReading()
        compose.pressTab("Bookmarks")
        compose.onNode(hasSetTextAction()).performTextInput("timetable")
        compose.waitUntil("the search", 10_000) { app.core.following.any { it.startsWith("books.allMarks ") && "timetable" in it } }
        returnInANewProcess()
        compose.waitUntil("the search again", 10_000) { app.core.following.any { it.startsWith("books.allMarks ") && "timetable" in it } }
        compose.onNode(hasSetTextAction()).assertTextContains("timetable")
    }

    @Test
    fun theSearchInABookComesBackWithItsWords() {
        openReading()
        compose.press("The Lighthouse Keeper")
        compose.openSearch("Contents and bookmarks")
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("the lamp")
        compose.press("Search the pages")
        compose.await("4 finds")
        returnInANewProcess()
        compose.await("4 finds")
        assertEquals("""{"q":"the lamp"}""", app.core.last("books.find"))
        compose.onNode(hasText("Search") and isSelectable()).assertIsSelected()
    }
}
