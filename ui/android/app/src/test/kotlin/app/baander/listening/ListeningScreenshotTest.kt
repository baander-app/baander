package app.baander.listening

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import app.baander.FakeCore
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitPictures
import app.baander.checkAccessibility
import app.baander.hold
import app.baander.listening.SampleListening.Companion.FEED
import app.baander.listening.SampleListening.Companion.NO_PODCAST
import app.baander.listening.SampleListening.Companion.REFUSED
import app.baander.listening.SampleListening.Companion.serveNoPodcasts
import app.baander.listening.SampleListening.Companion.serveSubscriptions
import app.baander.playing.SamplePlaying.showBook
import app.baander.playing.SamplePlaying.showDevices
import app.baander.press
import app.baander.pressTab
import app.baander.search.answerSearches
import com.github.takahirom.roborazzi.ExperimentalRoborazziApi
import com.github.takahirom.roborazzi.captureScreenRoboImage
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

private fun ComposeTestRule.subscribeTo(address: String) {
    onNode(hasSetTextAction()).performTextInput(address)
    // The page below the sheet has a button of this name too.
    onAllNodes(hasText("Subscribe") and hasClickAction()).onLast().performScrollTo().performClick()
}

private fun ComposeTestRule.openAtlas() {
    pressTab("All shows")
    press("Atlas of Small Inventions")
}

private fun ComposeTestRule.bring(app: TestApp) {
    press("Bring a list")
    app.pick(Documents.installed().add("overcast.opml"))
}

/** A phone has the sections as tabs, and a tablet has them in the sidebar. */
private fun ComposeTestRule.openSection(name: String) = onAllNodes(hasText(name) and hasClickAction()).onFirst().performClick()

/** Compares the pages of audiobooks and podcasts with their pictures in `src/test/screenshots`, on phones and on tablets. */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class ListeningScreenshotTest(private val page: Sample, private val screen: Screen, private val isDark: Boolean, private val textSize: Int) {
    enum class Screen(val size: String) {
        Phone("w412dp-h892dp-port"),
        SmallPhone("w360dp-h640dp-port"),
        PhoneSideways("w892dp-h412dp-land"),
        Tablet("w1280dp-h800dp-land"),
        UprightTablet("w800dp-h1280dp-port"),
    }

    /** The kind that a page belongs to, what tells that it is there, how it comes about, and what the core says besides the sample. */
    enum class Sample(val kind: String, val shown: String, val way: ComposeTestRule.(TestApp) -> Unit = {}, val prepare: FakeCore.() -> Unit = {}) {
        Books("Audiobooks", "Continue listening"),
        AllBooks("Audiobooks", "Order: Title", { pressTab("All audiobooks") }),
        BooksNotFound("Audiobooks", "No audiobook has these words", {
            pressTab("All audiobooks")
            onNodeWithContentDescription("Search audiobooks").performTextInput("zebra")
        }),
        Authors("Audiobooks", "Erik Mørk", { pressTab("Authors") }),
        BooksOfSeries("Audiobooks", "Ellen Winther · 2 books", { pressTab("Series"); press("The Keepers") }),
        Book("Audiobooks", "The Second Keeper", { hold("The Lamp on Hollow Point"); press("Details") }),
        BookPlaying("Audiobooks", "The Second Keeper", { hold("The Lamp on Hollow Point"); press("Details") }, { showBook(position = 19_500.0) }),
        BookDetails("Audiobooks", "Read by Morten Grunwald", { hold("The Lamp on Hollow Point"); press("Details"); press("Details") }, { showDevices() }),
        BookMenu("Audiobooks", "Mark as finished", { pressTab("All audiobooks"); hold("The Lamp on Hollow Point") }, { showDevices() }),
        BookWithoutChapters("Audiobooks", "This audiobook has no chapters.", { pressTab("All audiobooks"); press("Tide Tables for Beginners") }),
        Podcasts("Podcasts", "Shows"),
        PodcastsEmpty("Podcasts", "Subscribe to a podcast with its address.", {}, { serveNoPodcasts() }),
        Subscribe("Podcasts", "Address of the podcast", { press("Subscribe") }),
        SubscribeRefused("Podcasts", "Look for a link", { press("Subscribe"); subscribeTo(FEED) }, {
            serveSubscriptions("Podcasts", "For the children")
            refuse("podcasts.subscribe", NO_PODCAST)
        }),
        SubscribeListRefused("Podcasts", "This is no list of podcasts", { press("Subscribe"); bring(it) }, {
            serveSubscriptions("Podcasts", "For the children")
            refuse("podcasts.bringList", "This is no list of podcasts. Look for an export as OPML in the other app.")
        }),
        SubscribeBringing("Podcasts", "Bringing…", { press("Subscribe"); it.core.isAnswering = false; bring(it) }),
        PodcastsList("Podcasts", "are still to come", {}, { serveSubscriptions("Podcasts", waiting = 32, refused = REFUSED) }),
        PodcastsEmptyList("Podcasts", "are still to come", {}, {
            serveNoPodcasts()
            serveSubscriptions("Podcasts", waiting = 32, refused = REFUSED, canExport = false)
        }),
        AllShows("Podcasts", "Order: Title", { pressTab("All shows") }),
        AllShowsList("Podcasts", "are still to come", { openSection("All shows") }, { serveSubscriptions("Podcasts", waiting = 32, refused = REFUSED) }),
        ListRefused("Podcasts", "Podcasts that could not be added", { press("Show them") }, { serveSubscriptions("Podcasts", refused = REFUSED) }),
        Show("Podcasts", "Words of a title", { pressTab("All shows"); press("Harbour Talk") }),
        ShowOrder("Podcasts", "Oldest first", { pressTab("All shows"); press("Harbour Talk"); press("Newest first") }),
        ShowSpeed("Podcasts", "Use the default speed", { pressTab("All shows"); press("Harbour Talk"); press("Speed: 1.25×"); press("1.5×") }),
        ShowMessages("Podcasts", "Tell me about new episodes", { pressTab("All shows"); press("Harbour Talk"); press("Tell me about new episodes") }),
        ShowDetails("Podcasts", "somebody", { pressTab("All shows"); press("Harbour Talk"); press("Details") }),
        ShowNotReached("Podcasts", "Not reached since", { openAtlas() }),
        ShowOwnDetails("Podcasts", "End subscription", { openAtlas(); press("Details") }),
        ShowEnd("Podcasts", "End the subscription to", { openAtlas(); press("Details"); onNodeWithText("End subscription").performScrollTo().performClick() }),
        Episode("Podcasts", "Arrival", { hold("Ropes"); press("Details") }),
        EpisodeWithoutNotes("Podcasts", "This episode has no notes.", { pressTab("All shows"); press("Harbour Talk"); press("The winter that the bay froze") }),
        EpisodeDetails("Podcasts", "Podcast", { pressTab("All shows"); press("Harbour Talk"); press("Ropes"); press("Details") }),
        Found("Search", "Showing", { onNodeWithContentDescription("Search your library").performTextInput("wint") }, {
            show("library.mediaTypes", """{"value":{"types":[],"filled":["music","podcasts","audiobooks"]}}""")
        }),
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun thePageLooksAsRecorded() {
        RuntimeEnvironment.setQualifiers("en-rUS-${screen.size}-${if (isDark) "night" else "notnight"}-${if ("Phone" in screen.name) "hdpi" else "mdpi"}")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        val app = TestApp()
        SampleListening(app.core).into(app)
        SampleLibrary.answerSearches(app)
        page.prepare(app.core)
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.press(page.kind)
        page.way(compose, app)
        compose.await(page.shown)
        compose.awaitPictures(app.grethe.covers)
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Listening$page-$screen-${if (isDark) "Dark" else "Light"}-$textSize.png")
        compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    companion object {
        private val onTablet = listOf(Sample.Books, Sample.Authors, Sample.Book, Sample.Podcasts, Sample.Show, Sample.Episode, Sample.Found)
        private val inLargeText = onTablet + listOf(Sample.BookDetails, Sample.AllBooks, Sample.EpisodeWithoutNotes)

        /** What a subscription asks for, in the windows that leave it the least room. */
        private val ofSubscriptions = listOf(Sample.Subscribe, Sample.SubscribeRefused, Sample.SubscribeListRefused, Sample.ShowEnd)
        private val ofLists = listOf(Sample.PodcastsList, Sample.AllShowsList, Sample.ListRefused)
        private val onOtherPhones = listOf(Sample.Books, Sample.Book, Sample.Podcasts, Sample.Show, Sample.Episode)

        @JvmStatic
        @Parameters(name = "{0}, {1}, dark {2}, {3} percent")
        fun cases(): List<Array<Any>> =
            (Sample.entries.map { it to Screen.Phone } + onTablet.map { it to Screen.Tablet }).flatMap { (page, screen) -> listOf(true, false).map { arrayOf<Any>(page, screen, it, 100) } } +
                (inLargeText + ofSubscriptions + Sample.ShowOwnDetails).map { arrayOf<Any>(it, Screen.Phone, true, 200) } +
                ofSubscriptions.flatMap { page ->
                    listOf(arrayOf<Any>(page, Screen.Tablet, true, 100), arrayOf<Any>(page, Screen.SmallPhone, false, 200), arrayOf<Any>(page, Screen.PhoneSideways, true, 100))
                } +
                ofLists.flatMap { page ->
                    listOf(Screen.Tablet, Screen.UprightTablet, Screen.PhoneSideways).map { arrayOf<Any>(page, it, true, 100) } +
                        listOf(arrayOf<Any>(page, Screen.Phone, true, 200), arrayOf<Any>(page, Screen.SmallPhone, false, 200))
                } +
                listOf(arrayOf<Any>(Sample.PodcastsEmptyList, Screen.SmallPhone, false, 200)) +
                onOtherPhones.flatMap { page ->
                    listOf(arrayOf<Any>(page, Screen.SmallPhone, true, 100), arrayOf<Any>(page, Screen.SmallPhone, false, 200), arrayOf<Any>(page, Screen.PhoneSideways, true, 100))
                } +
                listOf(Sample.Books, Sample.Book, Sample.Show, Sample.Episode).flatMap { listOf(arrayOf<Any>(it, Screen.UprightTablet, true, 100), arrayOf<Any>(it, Screen.Tablet, true, 200)) }
    }
}
