package app.baander.listening

import androidx.activity.ComponentActivity
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performImeAction
import androidx.compose.ui.test.performTextInput
import app.baander.PUBLIC_SERVER
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.listening.SampleListening.Companion.FEED
import app.baander.listening.SampleListening.Companion.NO_PODCAST
import app.baander.listening.SampleListening.Companion.serveNoPodcasts
import app.baander.listening.SampleListening.Companion.serveSubscriptions
import app.baander.press
import app.baander.pressTab
import app.baander.session
import java.util.TimeZone
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The way to a new podcast, and the end of a subscription. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class SubscribingTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also { SampleListening(it.core).into(it) }
    private val core = app.core
    private val android = StateRestorationTester(compose)
    private var shown = app

    private fun open() {
        android.setContent { shown.Content() }
        compose.await("Recently played")
        compose.press("Podcasts")
    }

    private fun openSheet() {
        open()
        compose.press("Subscribe")
        compose.await("Address of the podcast")
    }

    private val field get() = compose.onNode(hasSetTextAction())
    private fun count(matcher: SemanticsMatcher) = compose.onAllNodes(matcher).fetchSemanticsNodes().size

    /** The page below the sheet has a button of this name too. */
    private fun send() {
        compose.onAllNodes(hasText("Subscribe") and hasClickAction()).onLast().performClick()
        compose.waitForIdle()
    }

    private fun asked() = core.calls.filter { it.startsWith("podcasts.subscribe ") }

    @Test
    fun anAddressLeadsToItsShow() {
        openSheet()
        compose.onNodeWithText("Everybody who can open Podcasts will see this podcast.").assertIsDisplayed()
        compose.onNodeWithText("Library").assertDoesNotExist()
        field.performTextInput(FEED)
        send()
        assertEquals(listOf("""podcasts.subscribe {"address":"$FEED","library":"podcasts"}"""), asked())
        compose.await("Words of a title")
        compose.onNodeWithText("Not reached since 24 December").assertIsDisplayed()
        compose.onNodeWithText("Subscribe to a podcast").assertDoesNotExist()
        compose.press("Back")
        compose.await("Continue listening")
        compose.press("Subscribe")
        field.assertTextContains("")
    }

    @Test
    fun theKeyboardSendsTheAddressAndASecondPressDoesNothing() {
        openSheet()
        core.isAnswering = false
        field.performTextInput(FEED)
        field.performImeAction()
        compose.await("Subscribing…")
        val button = compose.onNodeWithText("Subscribing…")
        assertEquals("A screen reader says it.", true, SemanticsProperties.LiveRegion in button.fetchSemanticsNode().config)
        button.performClick()
        field.performImeAction()
        assertEquals(1, asked().size)
        core.isAnswering = true
        compose.await("Words of a title")
    }

    @Test
    fun aRefusalStandsAtTheFieldAndKeepsWhatWasTyped() {
        core.refuse("podcasts.subscribe", NO_PODCAST, "no_podcast", 422)
        openSheet()
        field.performTextInput(FEED)
        send()
        compose.await(NO_PODCAST)
        assertEquals(NO_PODCAST, field.fetchSemanticsNode().config.getOrNull(SemanticsProperties.Error))
        field.assertTextContains(FEED)
        compose.onNodeWithText("Subscribing…").assertDoesNotExist()

        core.answer("podcasts.subscribe") { """{"show":"harbour-talk"}""" }
        send()
        // The library had this one before, and the address leads there as well.
        compose.await("Season 4")
        assertEquals(2, asked().size)
    }

    @Test
    fun somebodyWithSeveralLibrariesChoosesOne() {
        core.serveSubscriptions("Podcasts", "For the children")
        openSheet()
        compose.onNodeWithText("Everybody who can open Podcasts will see this podcast.").assertExists()
        compose.press("For the children")
        compose.onNodeWithText("For the children").assertIsSelected()
        compose.onNodeWithText("Everybody who can open For the children will see this podcast.").assertExists()
        field.performTextInput(FEED)
        send()
        assertEquals(listOf("""podcasts.subscribe {"address":"$FEED","library":"for-the-children"}"""), asked())
    }

    @Test
    fun nobodyHearsOfAnAnswerAfterCancel() {
        openSheet()
        core.isAnswering = false
        field.performTextInput(FEED)
        send()
        compose.press("Cancel")
        compose.awaitGone("Subscribe to a podcast")
        core.isAnswering = true
        compose.waitForIdle()
        compose.onNodeWithText("Words of a title").assertDoesNotExist()
        compose.onNodeWithText("Continue listening").assertExists()
    }

    @Test
    fun anActivityThatIsMadeAgainGoesOnWaiting() {
        core.serveSubscriptions("Podcasts", "For the children")
        openSheet()
        compose.press("For the children")
        field.performTextInput(FEED)
        core.isAnswering = false
        send()
        android.emulateSavedInstanceStateRestore()
        compose.await("Subscribing…")
        field.assertTextContains(FEED)
        compose.onNodeWithText("For the children").assertIsSelected()
        core.isAnswering = true
        compose.await("Words of a title")
        assertEquals(1, asked().size)
    }

    @Test
    fun whatWasTypedIsThereAfterAndroidHasEndedTheApp() {
        openSheet()
        field.performTextInput(FEED)
        shown = TestApp().also { SampleListening(it.core).into(it) }
        android.emulateSavedInstanceStateRestore()
        compose.await("Address of the podcast")
        field.assertTextContains(FEED)
        send()
        compose.await("Words of a title")
        assertEquals("""{"address":"$FEED","library":"podcasts"}""", shown.core.last("podcasts.subscribe"))
    }

    @Test
    fun aSheetThatComesBackWithoutTheServerSaysWhyNothingIsSent() {
        openSheet()
        field.performTextInput(FEED)
        shown = TestApp().also { SampleListening(it.core).into(it) }
        shown.core.serve("podcasts.subscriptions") { NOT_LOADED }
        android.emulateSavedInstanceStateRestore()
        compose.await("Your subscriptions could not be loaded.")
        field.assertTextContains(FEED)
        send()
        assertEquals(null, shown.core.last("podcasts.subscribe"))
    }

    @Test
    fun withoutALibraryThereIsNoButton() {
        core.serveSubscriptions()
        open()
        compose.await("Continue listening")
        compose.pressTab("All shows")
        compose.await("Order: Title")
        assertEquals(0, count(hasText("Subscribe")))
    }

    @Test
    fun aPageWithoutPodcastsSaysWhatToDo() {
        core.serveNoPodcasts()
        open()
        compose.await("Subscribe to a podcast with its address.")
        compose.press("Subscribe")
        compose.await("Address of the podcast")
        compose.press("Cancel")
        compose.pressTab("All shows")
        compose.await("Subscribe to a podcast with its address.")
        assertEquals(1, count(hasText("Subscribe") and hasClickAction()))

        core.serveSubscriptions()
        core.changed()
        compose.await(SampleListening.NO_LIBRARY)
        assertEquals(0, count(hasText("Subscribe")))
    }

    @Test
    fun aPageSaysThatThereAreNoneWhenNobodyKnowsMore() {
        core.serveNoPodcasts()
        core.serve("podcasts.subscriptions") { NOT_LOADED }
        open()
        compose.await("There are no podcasts yet.")
    }

    private fun openAtlas() {
        open()
        compose.pressTab("All shows")
        compose.press("Atlas of Small Inventions")
        compose.await("The zipper")
    }

    private fun askToEnd() {
        compose.press("Details")
        compose.press("End subscription")
        compose.await("End the subscription to Atlas of Small Inventions?")
        compose.onNodeWithText("The podcast goes for everybody who can open Podcasts, with its episodes", substring = true).assertIsDisplayed()
    }

    @Test
    fun theEndOfASubscriptionIsAskedForAndLeavesThePage() {
        openAtlas()
        askToEnd()
        compose.press("Keep it")
        compose.awaitGone("End the subscription to Atlas of Small Inventions?")
        assertEquals(null, core.last("podcasts.endSubscription"))

        askToEnd()
        compose.press("End subscription")
        assertEquals("""{"showId":"atlas"}""", core.last("podcasts.endSubscription"))
        compose.await("Order: Title")
        compose.awaitGone("Atlas of Small Inventions")
        compose.onNodeWithText("This podcast is no longer in your libraries.").assertDoesNotExist()
    }

    @Test
    fun anEndThatTheServerRefusesIsToldAndThePageStays() {
        core.refuse("podcasts.endSubscription", "The subscription could not be ended. Try again.")
        openAtlas()
        askToEnd()
        compose.press("End subscription")
        compose.await("The subscription could not be ended. Try again.")
        compose.onNodeWithText("The zipper").assertIsDisplayed()
    }

    @Test
    fun aShowOfSomebodyElseHasNoEnd() {
        open()
        compose.pressTab("All shows")
        compose.press("Harbour Talk")
        compose.press("Details")
        compose.await("somebody")
        assertEquals(0, count(hasText("End subscription")))
    }

    @Test
    fun theCoreLearnsWhoAsksAndWhichDayItIs() {
        val before = TimeZone.getDefault()
        TimeZone.setDefault(TimeZone.getTimeZone("GMT+05:30"))
        try {
            core.show("session", session(PUBLIC_SERVER, """{"id":"user_1","name":"Ghita Nørby","email":"ghita@baander.app","admin":true}"""))
            openAtlas()
            val show = core.following.last { it.startsWith("podcasts.show ") }
            assertTrue(show, """"administrator":true""" in show && """"utcOffset":330""" in show && """"shortMonths":["Jan",""" in show)
            assertTrue("${core.following}", """podcasts.subscriptions {}""" in core.following)
        } finally {
            TimeZone.setDefault(before)
        }
    }

    @Test
    fun anEpisodeWithoutAKnownLengthShowsNone() {
        core.serve("podcasts.continueListening") { SampleLibrary.list(listOf(EPISODE)) }
        open()
        val card = compose.onNode(hasText("Kites") and hasClickAction()).fetchSemanticsNode()
        assertEquals(listOf("Kites", "Atlas of Small Inventions"), card.config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text })
    }

    private companion object {
        const val NOT_LOADED = """{"rows":[],"failure":{"message":"Your subscriptions could not be loaded.","code":"server_error"}}"""
        const val EPISODE = """{"publicId":"kites","title":"Kites","show":{"publicId":"atlas","title":"Atlas of Small Inventions"},"progressText":"","marks":[]}"""
    }
}
