package app.baander.books

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.compose.ui.unit.dp
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.hold
import app.baander.languageOf
import app.baander.press
import app.baander.pressTab
import app.baander.reading.SampleReading
import app.baander.search.answerSearches
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The ways to a book: the section Books, its authors and series, the search and the bookmarks, alone and beside magazines. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class BooksFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core
    private val books = SampleBooks(core)

    private fun openReading(hasIssues: Boolean = false) {
        if (hasIssues) SampleReading(core).into(app)
        books.into(app, hasIssues)
        SampleLibrary.answerSearches(app)
        compose.setContent { books.Content(app) }
        compose.await("Recently played")
        compose.press("Reading")
    }

    private fun tabs() = listOf("Home", "All titles", "Books", "Bookmarks").filter {
        compose.onAllNodes(hasText(it) and isSelectable()).fetchSemanticsNodes().isNotEmpty()
    }
    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun isThere(text: String) = compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty()
    private fun asked() = core.following.last { it.startsWith("books.books ") }.substringAfter(' ')

    /** The first of the lists on a page is the one that holds the shelves. */
    private fun scrollTo(text: String) {
        compose.onAllNodes(hasScrollToIndexAction()).onFirst().performScrollToNode(hasText(text))
        compose.onAllNodesWithText(text).onFirst().assertIsDisplayed()
    }

    @Test
    fun anAccountWithBooksAloneHasNoPlaceForTitles() {
        openReading()
        compose.await("Recently added books")
        assertEquals(listOf("Home", "Books", "Bookmarks"), tabs())
        assertTrue("Nobody asks for magazines.", core.followed.none { it.startsWith("reading.") })
    }

    @Test
    fun whatWasReadLastStandsFirstWhateverItIs() {
        openReading(hasIssues = true)
        compose.await("The Lighthouse Keeper")
        assertEquals(listOf("Home", "All titles", "Books", "Bookmarks"), tabs())
        // The magazine was open in 1970, and the book on the last day of 2026.
        fun leftOf(card: String) = compose.onAllNodesWithText(card).onFirst().fetchSemanticsNode().positionInRoot.x
        assertTrue(leftOf("The Lighthouse Keeper") < leftOf("Harbour Weekly"))
        compose.press("The Lighthouse Keeper")
        compose.waitUntil("the reader", 10_000) { core.following.any { it.startsWith("books.reader ") } }
    }

    @Test
    fun thePageOfBooksHasWhatIsReadThenAuthorsSeriesAndAllTitles() {
        openReading()
        compose.pressTab("Books")
        for (title in listOf("Continue reading", "Authors", "Series", "All titles", "Winter Ferries")) scrollTo(title)
        assertEquals("""{"q":"","sort":"title_asc","limit":48}""", asked())

        scrollTo("Order: Title")
        compose.press("Order: Title")
        compose.press("Author")
        assertEquals("""{"q":"","sort":"author_asc","limit":48}""", asked())
        compose.press("Favorites")
        compose.await("You have no favorite books yet.")
        assertEquals("""{"q":"","sort":"author_asc","loved":true,"limit":48}""", asked())
        assertTrue("Whoever looks for some sees those alone.", !isThere("Continue reading"))
        compose.onNodeWithText("Favorites").assertIsOn()
        compose.press("Favorites")
        compose.onNodeWithContentDescription("Search books").performTextInput("harbour office")
        compose.awaitGone("Winter Ferries")
        scrollTo("Letters from the Harbour Office, with a Map of the Quays")
    }

    @Test
    fun authorsAndSeriesLeadToTheirBooks() {
        openReading()
        compose.pressTab("Books")
        scrollTo("Authors")
        compose.press("Authors")
        compose.onNodeWithContentDescription("Search authors").performTextInput("ghita")
        compose.awaitGone("Ove Sprogøe")
        compose.press("Ghita Nørby")
        compose.await("The Harbour, book 2.5")
        assertEquals("""{"author":"Ghita Nørby","limit":48}""", asked())
        back()
        back()
        scrollTo("Series")
        compose.press("Series")
        compose.press("The Harbour")
        compose.await("Book 2.5")
        assertEquals("""{"series":"The Harbour","limit":48}""", asked())
        compose.onNodeWithText("Ghita Nørby · 2 books").assertIsDisplayed()
    }

    private fun openFerries() {
        openReading()
        compose.pressTab("Books")
        scrollTo("Winter Ferries")
        compose.press("Winter Ferries")
        compose.await("Read again")
    }

    @Test
    fun aBookHasItsChaptersAndEachOpensThere() {
        openReading()
        compose.hold("The Lighthouse Keeper")
        compose.press("Details")
        compose.await("30\u00a0% read")
        compose.onNodeWithText("The Road North").assertIsSelected()
        compose.onNode(hasText("Part One") and hasClickAction()).assertDoesNotExist()
        compose.press("The Bridge")
        compose.waitUntil("the reader", 10_000) { core.following.any { """"place":{"section":1,"character":20000}""" in it } }
    }

    @Test
    fun aBookIsLovedAndMarkedAsRead() {
        openFerries()
        compose.press("Favorite")
        assertEquals("""{"kind":"book","publicId":"ferries","favorite":true}""", core.last("favorites.set"))
        compose.onNodeWithContentDescription("Favorite").assertIsOn()
        compose.press("Details")
        compose.await("A keeper, a lamp and a ferry that is late.")
        compose.press("Mark as unread")
        assertEquals("""{"bookId":"ferries","read":false}""", core.last("books.setRead"))
        compose.awaitGone("Read again")
        compose.press("Details")
        compose.press("Series · Book 3")
        compose.await("Ghita Nørby · 2 books")
    }

    @Test
    fun aBookThatIsReadAgainSaysHowFarAndNotThatItWasRead() {
        books.pages["ferries"] = 20
        openReading()
        compose.onAllNodes(hasText("Winter Ferries") and hasText("50\u00a0% read")).onFirst().assertExists()
        assertTrue(!isThere("Read"))
        val row = app.grethe.books.begun.rows.single { it.id == "ferries" }
        assertEquals("The check mark goes too.", true to false, row.isTrue("isRead") to row.isFinished)
    }

    @Test
    fun aProtectedBookIsListedWithItsReasonAndDoesNotOpen() {
        openReading()
        compose.pressTab("Books")
        scrollTo("Protected against copying")
        compose.press("The Locked Chest")
        compose.await("This book cannot be opened.")
        assertTrue(!isThere("Read"))
    }

    @Test
    fun theSearchOfTheLibraryFindsBooksByNameAndLeadsInsideThem() {
        openReading(hasIssues = true)
        compose.press("Search")
        compose.onNodeWithContentDescription("Search your library").performTextInput("Ghita")
        compose.await("Authors of books")
        for (found in listOf("The Lighthouse Keeper", "Winter Ferries")) compose.onNodeWithText(found).assertExists()
        scrollTo("Search inside the books")
        compose.press("Search inside the books")
        compose.await("No book has these words.")
        compose.onNode(hasText("Books") and isSelectable()).assertIsSelected()
        compose.press("Issues")
        compose.waitUntil(10_000) { core.following.any { it.startsWith("reading.search ") } }
    }

    @Test
    fun whereNoIssueHasTheWordsTheBooksThatHaveThemAreShown() {
        openReading(hasIssues = true)
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("the lamp")
        compose.press("Search the pages")
        compose.await("2 books")
        compose.press("Issues")
        compose.await(SampleReading.NOT_FOUND)
        assertTrue("Whoever wants to see the issues sees those.", !isThere("2 books"))
    }

    @Test
    fun theNewBooksAreAllOfThemWhateverSomebodyHasChosenOfTheList() {
        openReading()
        compose.pressTab("Books")
        scrollTo("Order: Title")
        compose.press("Favorites")
        compose.waitUntil("the favorites", 10_000) { "loved" in asked() }
        compose.pressTab("Home")
        compose.press("Recently added books")
        compose.waitUntil("the new ones", 10_000) { "added_desc" in asked() }
        assertTrue(asked(), "loved" !in asked())
    }

    @Test
    fun wordsThatAreTooCommonGetAnAnswerAndNoButtonThatAsksForThemAgain() {
        openReading()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("the")
        compose.press("Search the pages")
        compose.await(SampleBooks.TOO_COMMON)
        assertTrue(!isThere("Try again"))
    }

    @Test
    fun aFoundPassageOpensThereWithItsWordsAndAllOfThemInAList() {
        openReading()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("the lamp")
        compose.press("Search the pages")
        compose.await("2 books")
        compose.press("The Road North, 32\u00a0%")
        compose.waitUntil("the find", 10_000) { core.following.any { it.startsWith("books.reader ") && """"place":{"section":1,"character":13000}""" in it && """"q":"the lamp"""" in it } }
        back()
        compose.await("2 books")
        compose.press("All finds in this book")
        compose.await("4 finds")
        compose.onNode(hasText("Search") and isSelectable()).assertIsSelected()
    }

    @Test
    fun theBookmarksOfBooksStandApartFromThoseOfIssues() {
        openReading(hasIssues = true)
        compose.pressTab("Bookmarks")
        compose.await("page 48")
        // The section above it is called so too.
        compose.onAllNodes(hasText("Books") and isSelectable()).onLast().performClick()
        compose.await("The timetable of 1911")
    }

    @Test
    fun aBookmarkOfABookThatIsNotOpenGetsANote() {
        openReading()
        compose.pressTab("Bookmarks")
        compose.await("The timetable of 1911")
        compose.hold("Bookmark, Before the Storm, 7\u00a0%, The timetable of 1911")
        compose.press("Edit the note")
        compose.onNodeWithContentDescription("Note").performTextReplacement("Ask Ove")
        compose.press("Save")
        compose.await("Ask Ove")
        compose.awaitGone("Bookmark, Before the Storm, 7\u00a0%, The timetable of 1911")
    }

    @Test
    fun aBookmarkWithoutANoteShowsTheWordsAtItsPlace() {
        openReading()
        compose.pressTab("Bookmarks")
        val words = "There were nine letters on the table."
        compose.await(words)
        val row = compose.onNodeWithText(words, substring = true)
        row.assertTextContains("Bookmark, The Road North, 22\u00a0%, $words", substring = true).assertHeightIsAtLeast(80.dp)
        assertEquals("en", row.fetchSemanticsNode().languageOf(words))
        assertEquals("The rest is the app's.", "", row.fetchSemanticsNode().languageOf("Bookmark, The Road North"))
        val noted = compose.onNodeWithText("The timetable of 1911", substring = true).fetchSemanticsNode()
        assertEquals("Nobody knows in which language a note is.", "", noted.languageOf("The timetable of 1911"))
    }

    @Test
    fun aBookmarkOpensItsPlaceAndItsMenuRemovesIt() {
        openReading()
        compose.pressTab("Bookmarks")
        compose.await("The timetable of 1911")
        compose.hold("Bookmark, Before the Storm, 7\u00a0%, The timetable of 1911")
        compose.press("Remove the bookmark")
        assertEquals("""{"bookId":"ferries","key":"bookmark-3","markId":"id-bookmark-3"}""", core.last("books.removeMark"))
        compose.awaitGone("Bookmark, Before the Storm, 7\u00a0%, The timetable of 1911")
        compose.press("Undo")
        compose.press("Bookmark, Before the Storm, 7\u00a0%, The timetable of 1911")
        compose.waitUntil("its place", 10_000) { core.following.any { it.startsWith("books.reader ") && """"character":3000""" in it } }
    }
}
