package app.baander.reading

import android.os.Looper
import android.view.KeyEvent
import androidx.activity.ComponentActivity
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.hasScrollToNodeAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performKeyInput
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToNode
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.pressKey
import app.baander.Page
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitPictures
import app.baander.checkAccessibility
import app.baander.hold
import app.baander.openSearch
import app.baander.press
import app.baander.pressKey
import app.baander.pressTab
import app.baander.putCameraAtTheLeft
import app.baander.readOn
import app.baander.reading.SampleReading.Companion.NOTE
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
import org.robolectric.Shadows.shadowOf

private fun ComposeTestRule.find(words: String) {
    onNodeWithContentDescription("Words on the pages").performTextInput(words)
    press("Search the pages")
}

private fun ComposeTestRule.leaveTheSheet() = pressKey(KeyEvent.KEYCODE_ESCAPE)

/** One in each color, over the headline and over lines that touch each other. */
private fun SampleReading.highlightSome() {
    highlight(12, "blue", 0..4)
    highlight(12, "yellow", 0..2, lines = 2..5, note = "Show this to Ghita")
    highlight(12, "green", 1..3, lines = 8..8)
    highlight(12, "pink", 2..4, lines = 11..13)
}

/** Compares the pages of magazines and an open issue with their pictures in `src/test/screenshots`, on a phone and on tablets. */
@OptIn(ExperimentalRoborazziApi::class, ExperimentalTestApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class ReadingScreenshotTest(private val page: Sample, private val screen: Screen, private val isDark: Boolean, private val textSize: Int) {
    enum class Screen(val size: String) {
        Phone("w412dp-h892dp-port"), Tablet("w1280dp-h800dp-land"), UprightTablet("w800dp-h1280dp-port"), PhoneSideways("w892dp-h412dp-land"),

        /** So long that the panel has its place beside the pages. */
        LongPhoneSideways("w932dp-h430dp-land"),
    }

    /** How a page comes about: what is pressed, what tells that it is there, and what the core says besides the sample. */
    enum class Sample(
        val shown: String, val way: ComposeTestRule.() -> Unit, val prepare: SampleReading.() -> Unit = {},
        /** The open issue, for one that is a page of the reader. */
        val opened: Page.Reader = Page.Reader("harbour-53"),
    ) {
        Home("Continue reading", {}),
        AllTitles("4 unread", { pressTab("All titles") }),
        Publication("5 issues, 4 unread", { pressTab("All titles"); press("Harbour Weekly") }),
        PublicationUnread("You have read all issues", { pressTab("All titles"); press("Harbour Weekly") }, {
            unreadOnly = true
            read += harbour.map { it.id }
            loved += "harbour"
        }),
        PublicationReadAll("Mark 4 issues as read?", { pressTab("All titles"); press("Harbour Weekly"); press("Mark all as read") }),
        PublicationMenu("Mark all as read", { pressTab("All titles"); hold("Harbour Weekly") }),
        Issue("Mark as unread", {
            pressTab("All titles")
            press("Harbour Weekly")
            await("2027")
            onNode(hasScrollToNodeAction()).performScrollToNode(hasText("31 December 2026"))
            press("31 December 2026")
        }),
        IssueMenu("Mark as unread", { hold("Harbour Weekly") }),
        Reader("of 64", { press("Harbour Weekly") }),
        ReaderWithAScreenReader("of 64", { press("Harbour Weekly") }),
        ReaderAtRest(SampleReading.headlineOf(12), { press("Harbour Weekly") }, { controlsRest = 3_000 }),
        ReaderFailed("This page could not be loaded.", { press("Harbour Weekly") }, { failed += 12 }),
        ReaderPairFailed("These pages could not be loaded.", { press("Harbour Weekly") }, { failed += 12..13 }),
        ReaderSmallPicture("of 64", { press("Harbour Weekly") }, {
            view["paper"] = "warm"
            undrawn += listOf(12 to true, 13 to false)
        }),
        ReaderDrawing("Drawing page 12…", { press("Harbour Weekly") }, { undrawn[12] = false }),
        ReaderUnreadable("Try again", { press("Harbour Weekly") }, { problems["harbour-53"] = "File not available" }),
        ReaderBookmarked("Next issue: 7 January 2027", { press("Harbour Weekly"); readOn() }, {
            pages["harbour-53"] = 63
            bookmarks.getValue("harbour-53")[64] = ""
        }),
        ReaderAfterAJump("Back to page 12", { press("Harbour Weekly"); press("Pages and bookmarks"); press("Page 14") }),
        ReaderAfterAJumpToTheEnd("Next issue: 7 January 2027", {
            press("Harbour Weekly")
            onNodeWithContentDescription("Page").performSemanticsAction(SemanticsActions.SetProgress) { it(1f) }
        }),
        ReaderPages("Bookmarks", { press("Harbour Weekly"); press("Pages and bookmarks") }, {
            pages["harbour-53"] = 12
            bookmarks.getValue("harbour-53")[13] = ""
        }),
        ReaderBookmarks("page 48", { press("Harbour Weekly"); press("Pages and bookmarks"); press("Bookmarks") }),
        ReaderBookmarksNone("No bookmarks yet", { press("Harbour Weekly"); press("Pages and bookmarks"); press("Bookmarks") }, { bookmarks.clear() }),
        ReaderNotice("Undo", { press("Harbour Weekly"); press("Remove the bookmark of page 12") }, { bookmarks.getValue("harbour-53")[12] = "" }),
        ReaderNoteOffered("Add a note", { press("Harbour Weekly"); press("Bookmark page 12") }),
        ReaderNote("Save", {
            press("Harbour Weekly")
            press("Bookmark page 12")
            press("Add a note")
            onNodeWithContentDescription("Note").performTextInput(NOTE)
        }),
        ReaderNoteNotSaved("These words are not saved yet.", {
            press("Harbour Weekly")
            press("Edit the note of page 12")
            onNodeWithContentDescription("Note").performTextInput(", and to Ghita")
            press("Cancel")
            press("Edit the note of page 12")
        }, { bookmarks.getValue("harbour-53")[12] = "Show this to Ove" }),
        ReaderNoted("of 64", { press("Harbour Weekly") }, { bookmarks.getValue("harbour-53")[12] = "Show this to Ove" }),
        ReaderHelp("Reading by touch", {
            press("Harbour Weekly")
            press("View")
            onNodeWithText("Help").performScrollTo().performClick()
        }),
        ReaderNoteOfAHighlight("Cancel", { press("Harbour Weekly"); press("Note") }, { select(12, 0..4) }),
        ReaderPlaceNotSaved("Your place could not be saved yet.", { press("Harbour Weekly") }, { placeProblem = "Your place could not be saved yet." }),
        ReaderAtTheEnd("This is the newest issue.", { press("Harbour Weekly") }, {
            pages.remove("harbour-53")
            pages["harbour-1"] = 64
        }, Page.Reader("harbour-1")),
        ReaderSelection("of 64", { press("Harbour Weekly") }, { select(12, 1..3) }),
        ReaderSelectionAtTheEdge("of 64", { press("Harbour Weekly") }, {
            zoomTo(2.5)
            select(12, 1..1)
        }),
        ReaderSelectionTooLong("Select less", { press("Harbour Weekly") }, {
            problem = "A highlight has at most 4,000 characters. Select less."
            select(12, 0..4)
        }),
        ReaderHighlights("of 64", { press("Harbour Weekly") }, { highlightSome() }),
        ReaderHighlightsInverted("of 64", { press("Harbour Weekly") }, {
            view["paper"] = "inverted"
            highlightSome()
        }),
        ReaderHighlightOpen("of 64", {
            press("Harbour Weekly")
            onNodeWithContentDescription("Yellow highlight, page 12, library opens its").performSemanticsAction(SemanticsActions.OnClick)
        }, { highlightSome() }),
        ReaderWordCursor("of 64", {
            press("Harbour Weekly")
            onNodeWithContentDescription("Page 12 of 64").performKeyInput { pressKey(Key.Enter) }
        }),
        ReaderFinds("of 64", { find("harbour library"); press("Page 12") }, opened = Page.Reader("harbour-53", 12, "harbour library")),
        ReaderFindChosen("3 of 8 pages", { press("Harbour Weekly"); openSearch(); find("harbour"); press("Page 13") }),
        ReaderAsText("${SampleReading.headlineOf(12)}.", { press("Harbour Weekly"); press("View"); press("Read as text"); leaveTheSheet() }),
        ReaderAsTextWithAFind("3 of 8 pages", {
            press("Harbour Weekly")
            openSearch()
            find("harbour")
            press("Page 13")
            press("View")
            press("Read as text")
            leaveTheSheet()
        }),
        ReaderAsTextInverted("${SampleReading.headlineOf(12)}.", { press("Harbour Weekly"); press("View"); press("Read as text"); leaveTheSheet() }, { view["paper"] = "inverted" }),
        ReaderScrolled("of 64", { press("Harbour Weekly") }, {
            view["layout"] = "scroll"
            bookmarks.getValue("harbour-53")[12] = ""
        }),
        ReaderHighlightRows("page 48", { press("Harbour Weekly"); press("Pages and bookmarks"); press("Bookmarks") }, { highlightSome() }),
        ReaderView("Two where they fit", { press("Harbour Weekly"); press("View") }, { view["paper"] = "warm" }),
        ReaderViewOfAnEnlargedPage("Size, 250\u00a0%", { press("Harbour Weekly"); press("View") }, { zoomTo(2.5) }),
        ReaderWarm("of 64", { press("Harbour Weekly") }, { view["paper"] = "warm" }),
        ReaderDimmed("of 64", { press("Harbour Weekly") }, { view["paper"] = "dimmed" }),
        ReaderInverted("of 64", { press("Harbour Weekly") }, { view["paper"] = "inverted" }),
        // From right to left.
        ReaderComic("No. 2, 2019 · A Quiet Day", { press("Sample Tales") }, { addTales() }, Page.Reader("tales-2")),
        ReaderComicAtTheEnd("Next issue: No. 3, 2019", { press("Sample Tales") }, { addTales(page = 64) }, Page.Reader("tales-2")),
        ReaderComicPages("Bookmarks", { press("Sample Tales"); press("Pages and bookmarks") }, { addTales() }, Page.Reader("tales-2")),
        ReaderComicView("Reading direction of this title", { press("Sample Tales"); press("View") }, { addTales() }, Page.Reader("tales-2")),
        ComicHome(SampleReading.LATE_TALE, {}, {
            addTales()
            pages["tales-0"] = 40
        }),
        Comics("4 issues, 4 unread", { pressTab("All titles"); press("Sample Tales") }, { addTales() }),
        ReaderSearchBefore("Last searches", { press("Harbour Weekly"); openSearch() }),
        ReaderSearch("8 pages", { press("Harbour Weekly"); openSearch(); find("harbour") }),
        ReaderSearchWithoutText("No words of this issue can be searched so far.", { press("Harbour Weekly"); openSearch() }, { hasText = false }),
        Highlights("page 48", { pressTab("Bookmarks") }, { highlightSome() }),
        Bookmarks("page 48", { pressTab("Bookmarks") }),
        BookmarksNone("No bookmarks yet", { pressTab("Bookmarks") }, { bookmarks.clear() }),
        BookmarkMenu("Remove the bookmark", { pressTab("Bookmarks"); hold("Harbour Weekly, 24 December 2026, page 7") }),
        PageSearch("4 pages in 2 issues", { find("harbour") }),
        PageSearchNothing(SampleReading.NOT_FOUND, { find("zebra") }),
        LibrarySearch("Search inside the issues", { press("Search"); onNodeWithContentDescription("Search your library").performTextInput("Harbour December") }),
        LibrarySearchWithoutIssues("Add a date", {
            press("Search")
            onNodeWithContentDescription("Search your library").performTextInput("garden")
        }),
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun thePageLooksAsRecorded() {
        RuntimeEnvironment.setQualifiers("en-rUS-${screen.size}-${if (isDark) "night" else "notnight"}-${if ("Phone" in screen.name) "hdpi" else "mdpi"}")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        if (page == Sample.ReaderWithAScreenReader) compose.activity.turnOnScreenReader()
        val app = TestApp()
        // However long a slow computer takes, the controls are there.
        SampleReading(app.core).apply { controlsRest = 3_600_000 }.apply(page.prepare).into(app)
        SampleLibrary.answerSearches(app)
        compose.setContent { app.Content() }
        compose.await("Recently played")
        if (screen == Screen.PhoneSideways) compose.activity.putCameraAtTheLeft()
        compose.press("Reading")
        page.way(compose)
        compose.await(page.shown)
        compose.awaitPictures(app.grethe.covers)
        val isReader = page.name.startsWith("Reader")
        if (isReader) awaitPages(app)
        if (page == Sample.ReaderAtRest) compose.mainClock.advanceTimeBy(4_000)
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Reading$page-$screen-${if (isDark) "Dark" else "Light"}-$textSize.png")
        if (page != Sample.ReaderAtRest) compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    /**
     * The decoded pages come through Android's main queue, which a rule leaves alone. Before the first page is asked for,
     * nothing is awaited either.
     */
    private fun awaitPages(app: TestApp) {
        val model = app.grethe.reader(page.opened, left = null)
        compose.waitUntil("the pages", 10_000) {
            shadowOf(Looper.getMainLooper()).idle()
            model.awaited == 0 && (page == Sample.ReaderUnreadable || app.core.last("reading.picture") != null)
        }
    }

    companion object {
        private val onTablet =
            listOf(
                Sample.Home, Sample.Publication, Sample.Issue, Sample.Reader, Sample.ReaderAtRest, Sample.ReaderSearch, Sample.PageSearch, Sample.Bookmarks,
                Sample.ReaderBookmarked, Sample.ReaderPages, Sample.ReaderBookmarks, Sample.ReaderNote, Sample.ReaderView, Sample.ReaderInverted,
                Sample.ReaderSelection, Sample.ReaderHighlights, Sample.ReaderHighlightOpen, Sample.ReaderHighlightRows, Sample.Highlights,
                Sample.PublicationReadAll, Sample.ReaderComic, Sample.ReaderComicPages, Sample.ReaderPairFailed, Sample.ReaderSmallPicture,
                Sample.ReaderAfterAJump, Sample.ReaderWithAScreenReader, Sample.ReaderNoteOffered, Sample.ReaderFindChosen, Sample.ReaderAsText, Sample.ReaderScrolled, Sample.ReaderNoted,
            )
        private val inLargeText =
            listOf(
                Sample.Home, Sample.Publication, Sample.Issue, Sample.Reader, Sample.ReaderFailed, Sample.ReaderSearch, Sample.PageSearch, Sample.Bookmarks,
                Sample.ReaderAfterAJumpToTheEnd, Sample.ReaderPages, Sample.ReaderBookmarks, Sample.ReaderNote, Sample.ReaderView,
                Sample.ReaderSelection, Sample.ReaderSelectionTooLong, Sample.ReaderHighlightRows, Sample.Highlights,
                Sample.ReaderAsText, Sample.ReaderFindChosen, Sample.ReaderSearchBefore, Sample.ReaderAtTheEnd, Sample.ReaderNoteOffered, Sample.ReaderNoteNotSaved, Sample.ReaderHelp,
                Sample.PublicationReadAll, Sample.PublicationUnread, Sample.ReaderComic, Sample.ReaderComicView, Sample.Comics,
            )

        @JvmStatic
        @Parameters(name = "{0}, {1}, dark {2}, {3} percent")
        fun cases(): List<Array<Any>> {
            val usual = (Sample.entries - Sample.ReaderPairFailed).map { it to Screen.Phone } + onTablet.map { it to Screen.Tablet }
            return usual.flatMap { (page, screen) -> listOf(true, false).map { arrayOf<Any>(page, screen, it, 100) } } +
                inLargeText.map { arrayOf<Any>(it, Screen.Phone, true, 200) } +
                listOf(Sample.Comics to Screen.UprightTablet, Sample.ReaderPages to Screen.UprightTablet, Sample.ReaderPages to Screen.PhoneSideways)
                    .flatMap { (page, screen) -> listOf(true, false).map { arrayOf<Any>(page, screen, it, 100) } } +
                listOf(Sample.Reader, Sample.ReaderPages, Sample.ReaderAfterAJump, Sample.ReaderView).map { arrayOf<Any>(it, Screen.LongPhoneSideways, true, 100) } +
                listOf(Sample.Reader, Sample.ReaderSearch).flatMap {
                    listOf(arrayOf<Any>(it, Screen.Tablet, true, 200), arrayOf<Any>(it, Screen.UprightTablet, true, 100))
                }
        }
    }
}
