package app.baander.books

import androidx.activity.ComponentActivity
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performKeyInput
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.pressKey
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitPictures
import app.baander.checkAccessibility
import app.baander.hold
import app.baander.openSearch
import app.baander.press
import app.baander.pressTab
import app.baander.putCameraAtTheLeft
import app.baander.reading.SampleReading
import app.baander.search.answerSearches
import app.baander.turnOnScreenReader
import com.github.takahirom.roborazzi.ExperimentalRoborazziApi
import com.github.takahirom.roborazzi.captureScreenRoboImage
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

private fun ComposeTestRule.find(words: String) {
    onNodeWithContentDescription("Words on the pages").performTextInput(words)
    press("Search the pages")
}

private fun ComposeTestRule.openKeeper() = press("The Lighthouse Keeper")
private fun ComposeTestRule.scrollTo(text: String) = onAllNodes(hasScrollToIndexAction()).onFirst().performScrollToNode(hasText(text))

/** The section above the list is called so too. */
private fun ComposeTestRule.chooseBooks() = onAllNodes(hasText("Books") and isSelectable()).onLast().performClick()

/** Compares the pages of books and an open book with their pictures in `src/test/screenshots`, on a phone and on tablets. */
@OptIn(ExperimentalRoborazziApi::class, ExperimentalTestApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class BooksScreenshotTest(private val page: Sample, private val screen: Screen, private val isDark: Boolean, private val textSize: Int) {
    enum class Screen(val size: String) {
        Phone("w412dp-h892dp-port"), Tablet("w1280dp-h800dp-land"), UprightTablet("w800dp-h1280dp-port"), PhoneSideways("w892dp-h412dp-land"),

        /** So long that the panel has its place beside the pages. */
        LongPhoneSideways("w932dp-h430dp-land"),
    }

    /** How a page comes about: what is pressed, what tells that it is there, and what the sample does before and after that. */
    enum class Sample(
        val shown: String, val way: ComposeTestRule.() -> Unit, val hasIssues: Boolean = false, val prepare: SampleBooks.() -> Unit = {}, val then: SampleBooks.() -> Unit = {},
    ) {
        Home("Recently added books", {}, hasIssues = true),
        Books("Authors", { pressTab("Books") }),
        AllBooks("Winter Ferries", { pressTab("Books"); scrollTo("Protected against copying") }),
        Favorites("You have no favorite books yet.", { pressTab("Books"); scrollTo("Favorites"); press("Favorites") }),
        Authors("Ove Sprogøe", { pressTab("Books"); press("Authors") }),
        Author("The Harbour, book 2.5", { pressTab("Books"); press("Authors"); press("Ghita Nørby") }),
        Series("Book 2.5", { pressTab("Books"); scrollTo("Series"); press("Series"); press("The Harbour") }),
        Book("Part Two", { hold("The Lighthouse Keeper"); press("Details") }),
        BookDetails("A keeper, a lamp and a ferry that is late.", { hold("The Lighthouse Keeper"); press("Details"); press("Details") }),
        BookProtected("This book cannot be opened.", { pressTab("Books"); scrollTo("The Locked Chest"); press("The Locked Chest") }),
        Menu("Add to favorites", { hold("The Lighthouse Keeper") }),
        Reader("12 minutes left in this chapter", { openKeeper() }),
        ReaderWithAScreenReader("12 minutes left in this chapter", { openKeeper() }),
        ReaderBookmarked("22\u00a0%", { openKeeper() }, prepare = { pages["keeper"] = 9 }),
        ReaderInverted("12 minutes left in this chapter", { openKeeper() }, prepare = {
            view["paper"] = "inverted"
            pages["keeper"] = 9
        }),
        ReaderPreparing("Opening the book…", { openKeeper() }, prepare = { status = "preparing" }),
        ReaderFailedPart("This part of the book could not be loaded.", { openKeeper() }, then = { fail("This part of the book could not be loaded.") }),
        ReaderFailed("Try again", { openKeeper() }, prepare = {
            status = "failed"
            message = "The book could not be prepared for reading."
        }),
        ReaderOldBrowser("Books need an update", { openKeeper() }, prepare = { browser = BrowserProblem("com.google.android.webview", "Android System WebView", "120") }),
        ReaderContents("Part Two", { openKeeper(); press("Contents and bookmarks") }),
        ReaderBookmarks("Read this to Ove", { openKeeper(); press("Contents and bookmarks"); press("Bookmarks") }),
        ReaderSearch("4 finds", { openKeeper(); openSearch("Contents and bookmarks"); find("the lamp") }),
        ReaderSearchBefore("Last searches", { openKeeper(); openSearch("Contents and bookmarks") }),
        ReaderFindChosen("3 of 4", { openKeeper(); openSearch("Contents and bookmarks"); find("the lamp"); press("The Bridge, 55\u00a0%") }),
        ReaderAtTheEnd("Winter Ferries", { openKeeper() }, prepare = { pages["keeper"] = 39 }),
        ReaderEnlarged("Back to the page", { openKeeper() }, then = { enlarge("picture") }),
        ReaderTypefaces("Easy to read", { openKeeper(); press("View") }, prepare = { view["typeface"] = "readable" }),
        ReaderAfterAJump("50\u00a0%", { openKeeper(); press("Contents and bookmarks"); press("The Bridge") }),
        ReaderSlider("12 minutes left in this chapter", {
            openKeeper()
            await("12 minutes left in this chapter")
            onNodeWithContentDescription("Place in the book").performTouchInput {
                down(center)
                moveTo(center.copy(x = width * 0.4f))
            }
            val name = SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "What the Ferryman Said about the Lamp on the Outer Mole, 40\u00a0%")
            waitUntil("its name", 10_000) { onAllNodes(name).fetchSemanticsNodes().isNotEmpty() }
        }),
        ReaderSelection("12 minutes left in this chapter", { openKeeper() }, then = { select("Nobody on the quay") }),
        ReaderSelectionTooLong("Select less", { openKeeper() }, prepare = { problem = "A highlight has at most 4,000 characters. Select less." }, then = { select("Nobody") }),
        ReaderHighlightOpen("12 minutes left in this chapter", { openKeeper() }, then = { pressMark("highlight-1") }),
        ReaderNote("Go to the note", { openKeeper() }, then = { pressNote() }),
        ReaderNoteWritten("Save", { openKeeper(); press("Bookmark this page"); press("Add a note") }),
        ReaderLink("https://quay.baander.app/timetable", { openKeeper() }, then = { pressLink("https://quay.baander.app/timetable") }),
        ReaderView("Text size, 100 %", { openKeeper(); press("View") }),
        ReaderWordCursor("12 minutes left in this chapter", {
            openKeeper()
            await("12 minutes left in this chapter")
            onNodeWithContentDescription("The Road North, 30\u00a0%").performKeyInput { pressKey(Key.Enter) }
        }),
        Search("2 books", { find("the lamp") }, hasIssues = true),
        Bookmarks("The timetable of 1911", { pressTab("Bookmarks"); await("Page 48"); chooseBooks() }, hasIssues = true),
        LibrarySearch("Search inside the books", { press("Search"); onNodeWithContentDescription("Search your library").performTextInput("Ghita") }),
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun thePageLooksAsRecorded() {
        RuntimeEnvironment.setQualifiers("en-rUS-${screen.size}-${if (isDark) "night" else "notnight"}-${if ("Phone" in screen.name) "hdpi" else "mdpi"}")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        if (page == Sample.ReaderWithAScreenReader) compose.activity.turnOnScreenReader()
        val app = TestApp()
        if (page.hasIssues) SampleReading(app.core).into(app)
        // However long a slow computer takes, the controls are there.
        val books = SampleBooks(app.core).apply { controlsRest = 3_600_000 }.apply(page.prepare).also { it.into(app, page.hasIssues) }
        SampleLibrary.answerSearches(app)
        compose.setContent { books.Content(app) }
        compose.await("Recently played")
        if (screen == Screen.PhoneSideways) compose.activity.putCameraAtTheLeft()
        compose.press("Reading")
        page.way(compose)
        books.apply(page.then)
        compose.await(page.shown)
        compose.awaitPictures(app.grethe.covers)
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Books$page-$screen-${if (isDark) "Dark" else "Light"}-$textSize.png")
        compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    companion object {
        private val onTablet = listOf(
            Sample.Home, Sample.Books, Sample.AllBooks, Sample.Book, Sample.BookDetails, Sample.Reader, Sample.ReaderBookmarked, Sample.ReaderPreparing, Sample.ReaderContents,
            Sample.ReaderSearch, Sample.ReaderSlider, Sample.ReaderSelection, Sample.ReaderNote, Sample.ReaderLink, Sample.ReaderView, Sample.Search, Sample.Bookmarks,
            Sample.ReaderAfterAJump, Sample.ReaderFindChosen, Sample.ReaderAtTheEnd,
        )
        private val inLargeText = listOf(
            Sample.ReaderFindChosen, Sample.ReaderAtTheEnd,
            Sample.Home, Sample.Books, Sample.AllBooks, Sample.Book, Sample.BookDetails, Sample.Reader, Sample.ReaderPreparing, Sample.ReaderContents, Sample.ReaderBookmarks,
            Sample.ReaderAfterAJump, Sample.ReaderSlider, Sample.ReaderSelection, Sample.ReaderNote, Sample.ReaderView, Sample.ReaderOldBrowser, Sample.Search,
        )

        @JvmStatic
        @Parameters(name = "{0}, {1}, dark {2}, {3} percent")
        fun cases(): List<Array<Any>> {
            val usual = Sample.entries.map { it to Screen.Phone } + onTablet.map { it to Screen.Tablet }
            return usual.flatMap { (page, screen) -> listOf(true, false).map { arrayOf<Any>(page, screen, it, 100) } } +
                inLargeText.map { arrayOf<Any>(it, Screen.Phone, true, 200) } +
                listOf(Sample.Reader, Sample.ReaderContents, Sample.Books).map { arrayOf<Any>(it, Screen.UprightTablet, true, 100) } +
                listOf(arrayOf<Any>(Sample.ReaderContents, Screen.PhoneSideways, true, 100)) +
                listOf(Sample.Reader, Sample.ReaderContents, Sample.ReaderAfterAJump, Sample.ReaderView).map { arrayOf<Any>(it, Screen.LongPhoneSideways, true, 100) }
        }
    }
}
