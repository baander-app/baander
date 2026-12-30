package app.baander.reading

import android.os.Looper
import androidx.activity.ComponentActivity
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performTextInput
import app.baander.Page
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitPictures
import app.baander.checkAccessibility
import app.baander.hold
import app.baander.press
import app.baander.pressTab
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

/** Compares the pages of magazines and an open issue with their pictures in `src/test/screenshots`, on a phone and on tablets. */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class ReadingScreenshotTest(private val page: Sample, private val screen: Screen, private val isDark: Boolean, private val textSize: Int) {
    enum class Screen(val size: String) { Phone("w412dp-h892dp-port"), Tablet("w1280dp-h800dp-land"), UprightTablet("w800dp-h1280dp-port") }

    /** How a page comes about: what is pressed, what tells that it is there, and what the core says besides the sample. */
    enum class Sample(val shown: String, val way: ComposeTestRule.() -> Unit, val prepare: SampleReading.() -> Unit = {}) {
        Home("Continue reading", {}),
        AllTitles("4 unread", { pressTab("All titles") }),
        Publication("5 issues, 4 unread", { pressTab("All titles"); press("Harbour Weekly") }),
        Issue("Mark as unread", { pressTab("All titles"); press("Harbour Weekly"); press("31 December 2026") }),
        IssueMenu("Mark as unread", { hold("Harbour Weekly") }),
        Reader("of 64", { press("Harbour Weekly") }),
        ReaderAtRest(SampleReading.headlineOf(12), { press("Harbour Weekly") }),
        ReaderFailed("This page could not be loaded.", { press("Harbour Weekly") }, { failed += 12 }),
        ReaderUnreadable("Try again", { press("Harbour Weekly") }, { problems["harbour-53"] = "File not available" }),
        ReaderSearch("8 pages", { press("Harbour Weekly"); press("Search this issue"); find("harbour") }),
        ReaderSearchWithoutText("This issue has no searchable text.", { press("Harbour Weekly"); press("Search this issue") }, { hasText = false }),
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
        RuntimeEnvironment.setQualifiers("en-rUS-${screen.size}-${if (isDark) "night" else "notnight"}-${if (screen == Screen.Phone) "hdpi" else "mdpi"}")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        if (page != Sample.ReaderAtRest) compose.activity.turnOnScreenReader()
        val app = TestApp()
        SampleReading(app.core).apply(page.prepare).into(app)
        SampleLibrary.answerSearches(app)
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.press("Reading")
        page.way(compose)
        compose.await(page.shown)
        compose.awaitPictures(app.grethe.covers)
        val isReader = page.name.startsWith("Reader")
        if (isReader) awaitPages(app.grethe.reader(Page.Reader("harbour-53"), left = null))
        if (page == Sample.ReaderAtRest) compose.mainClock.advanceTimeBy(4_000)
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Reading$page-$screen-${if (isDark) "Dark" else "Light"}-$textSize.png")
        if (page != Sample.ReaderAtRest) compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    /** The decoded pages come through Android's main queue, which a rule leaves alone. */
    private fun awaitPages(model: ReaderModel) = compose.waitUntil("the pages", 10_000) {
        shadowOf(Looper.getMainLooper()).idle()
        model.awaited == 0
    }

    companion object {
        private val onTablet =
            listOf(Sample.Home, Sample.Publication, Sample.Issue, Sample.Reader, Sample.ReaderAtRest, Sample.ReaderSearch, Sample.PageSearch)
        private val inLargeText =
            listOf(Sample.Home, Sample.Publication, Sample.Issue, Sample.Reader, Sample.ReaderFailed, Sample.ReaderSearch, Sample.PageSearch)

        @JvmStatic
        @Parameters(name = "{0}, {1}, dark {2}, {3} percent")
        fun cases(): List<Array<Any>> {
            val usual = Sample.entries.map { it to Screen.Phone } + onTablet.map { it to Screen.Tablet }
            return usual.flatMap { (page, screen) -> listOf(true, false).map { arrayOf<Any>(page, screen, it, 100) } } +
                inLargeText.map { arrayOf<Any>(it, Screen.Phone, true, 200) } +
                listOf(Sample.Reader, Sample.ReaderSearch).flatMap {
                    listOf(arrayOf<Any>(it, Screen.Tablet, true, 200), arrayOf<Any>(it, Screen.UprightTablet, true, 100))
                }
        }
    }
}
