package app.baander.reading

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performImeAction
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.hold
import app.baander.languageOf
import app.baander.press
import app.baander.search.answerSearches
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Titles and issues in the search of the library, and the search for words on their pages. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class PageSearchTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core
    private val reading = SampleReading(core).also { it.into(app) }

    private fun open(kind: String) {
        SampleLibrary.answerSearches(app)
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.press(kind)
    }

    private val field get() = compose.onNodeWithContentDescription("Words on the pages")
    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun asked(name: String) = core.following.filter { it.startsWith("$name ") }.map { it.substringAfter("\"q\":\"").substringBefore('"') }

    private fun scrollTo(text: String) {
        compose.onNode(hasScrollToIndexAction()).performScrollToNode(hasText(text, substring = true))
        compose.onNodeWithText(text, substring = true).assertIsDisplayed()
    }

    @Test
    fun wordsAreLookedForOnceSomebodyAsksForThem() {
        open("Reading")
        compose.press("Search the pages")
        field.performTextInput(" harbour ")
        compose.mainClock.advanceTimeBy(2_000)
        compose.waitForIdle()
        assertTrue("Nobody has asked yet, and never without words.", "reading.search" !in core.followed)
        field.performImeAction()
        compose.await("4 pages in 2 issues")
        assertEquals(listOf("harbour"), asked("reading.search"))
        field.assertTextContains("harbour")

        back()
        compose.await("Continue reading")
        assertTrue(compose.onAllNodesWithText("harbour").fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun aFoundPageOpensThereAndBackLeadsToTheOthers() {
        reading.language = "da"
        open("Reading")
        field.performTextInput("harbour")
        compose.press("Search the pages")
        compose.await("31 December 2026 · No. 53")
        // What looks like markup in the text of a page is text.
        val line = "…says the new harbourmaster, who counts the masts <b>every</b> morning before the ferry leaves…"
        compose.onAllNodesWithText(line).onFirst().assertIsDisplayed()
        assertEquals("da", compose.onAllNodesWithText(line, useUnmergedTree = true).onFirst().fetchSemanticsNode().languageOf(line))
        compose.press("Page 13")
        compose.waitUntil(10_000) { core.following.any { it.startsWith("""reading.reader {"issueId":"harbour-53","page":13,""") } }
        back()
        compose.await("4 pages in 2 issues")

        compose.press("Harbour Weekly")
        compose.await("No. 53 · 64 pages · Page 12 of 64")
        compose.press("Continue")
        compose.waitUntil(10_000) { core.following.any { it.startsWith("""reading.reader {"issueId":"harbour-53","dates":""") } }
    }

    @Test
    fun otherWordsHaveAPageOfTheirOwnAndTheSameOnesAreAskedForAgain() {
        open("Reading")
        field.performTextInput("harbour")
        compose.press("Search the pages")
        compose.await("4 pages in 2 issues")
        field.performTextClearance()
        field.performTextInput("zebra")
        compose.press("Search the pages")
        compose.await("No page has these words. Pages that are only pictures are found once the server has read them.")
        back()
        compose.await("4 pages in 2 issues")
        field.assertTextContains("harbour")
        compose.press("Search the pages")
        assertEquals("reading.search retry", core.calls.last { it.startsWith("reading.search") })
    }

    @Test
    fun aSearchThatFailedCanBeTriedAgain() {
        core.serve("reading.search") { """{"value":null,"failure":{"message":"The pages could not be searched.","code":"server_error"}}""" }
        open("Reading")
        field.performTextInput("harbour")
        compose.press("Search the pages")
        compose.await("The pages could not be searched.")
        compose.press("Try again")
        assertEquals("reading.search retry", core.calls.last { it.endsWith("retry") })
    }

    private fun search(words: String) {
        open("Search")
        compose.onNodeWithContentDescription("Search your library").performTextInput(words)
        compose.waitUntil(10_000) { core.followed.any { it == "search.music" } }
        compose.waitForIdle()
    }

    @Test
    fun theLibraryIsSearchedForTitlesAndIssuesToo() {
        search("Harbour December")
        scrollTo("31 December 2026 · No. 53")
        compose.onNodeWithText("Issues").assertIsDisplayed()
        assertEquals("""{"q":"Harbour December","titles":4,"issues":4,"dates"""", core.following.first { it.startsWith("search.reading ") }.substringAfter(' ').substringBefore("\":{") + "\"")
        compose.hold("31 December 2026 · No. 53")
        compose.press("Details")
        compose.await("No. 53 · 64 pages · Page 12 of 64")
    }

    @Test
    fun missingIssuesAreExplainedAndTheWordsLeadToThePages() {
        search("harbour")
        scrollTo("Add a date, a week, a number or the name of a story to find an issue.")
        scrollTo("Search inside the issues")
        compose.press("Search inside the issues")
        compose.await("4 pages in 2 issues")
        back()
        compose.await("Search inside the issues")
    }

    @Test
    fun wordsThatNothingHasInItsNameCanStillBeOnAPage() {
        search("zebra")
        compose.await("Nothing in your library matches “zebra”.")
        assertTrue("It is said once.", compose.onAllNodesWithText("No titles or issues", substring = true).fetchSemanticsNodes().isEmpty())
        compose.press("Search inside the issues")
        compose.await(SampleReading.NOT_FOUND)
    }

    @Test
    fun anAccountWithoutMagazinesSearchesForNone() {
        core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":["music"]}}""")
        search("harbour")
        compose.await("Glass Harbour")
        assertTrue("search.reading" !in core.followed)
        compose.awaitGone("Search inside the issues")
    }
}
