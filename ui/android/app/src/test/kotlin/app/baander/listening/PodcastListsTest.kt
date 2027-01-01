package app.baander.listening

import android.accessibilityservice.AccessibilityServiceInfo
import android.content.Intent
import android.view.View
import android.view.accessibility.AccessibilityManager
import androidx.activity.ComponentActivity
import androidx.compose.ui.platform.ViewRootForTest
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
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
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.listening.SampleListening.Companion.BROUGHT
import app.baander.listening.SampleListening.Companion.FEED
import app.baander.listening.SampleListening.Companion.NO_ANSWER
import app.baander.listening.SampleListening.Companion.REFUSED
import app.baander.listening.SampleListening.Companion.TOO_LARGE
import app.baander.listening.SampleListening.Companion.UNREADABLE
import app.baander.listening.SampleListening.Companion.serveNoPodcasts
import app.baander.listening.SampleListening.Companion.serveSubscriptions
import app.baander.press
import app.baander.pressTab
import java.io.RandomAccessFile
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** A list of podcasts that comes from another app, how the server works through it, and the subscriptions as such a list. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class PodcastListsTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also { SampleListening(it.core).into(it) }
    private val core = app.core
    private val android = StateRestorationTester(compose)
    private val documents = Documents.installed()
    private var shown = app

    private fun open() {
        android.setContent { shown.Content() }
        compose.await("Recently played")
        compose.press("Podcasts")
        compose.await("All shows")
    }

    private fun openSheet() {
        open()
        compose.press("Subscribe")
        compose.await("Address of the podcast")
    }

    private fun openAllShows() {
        open()
        compose.pressTab("All shows")
        compose.await("Order: Title")
    }

    private fun bring(name: String = "overcast.opml", bytes: ByteArray = LIST) {
        compose.press("Bring a list")
        app.pick(documents.add(name, bytes))
    }

    private fun brought(app: TestApp = this.app) = app.core.calls.filter { it.startsWith("podcasts.bringList ") }
    private fun ended() = core.calls.filter { it.startsWith("podcasts.endList ") }
    private fun button(label: String) = compose.onNode(hasText(label) and hasClickAction())

    /** The page below the sheet has a button of this name too. */
    private val subscribe get() = compose.onAllNodes(hasText("Subscribe") and hasClickAction()).onLast()

    @Test
    fun aListGoesToTheChosenLibraryAndItsResultIsToldOverThePage() {
        core.serveSubscriptions("Podcasts", "For the children")
        openSheet()
        compose.onNodeWithText("You have podcasts in another app? Save them there as an OPML file and bring the whole list.").assertIsDisplayed()
        compose.press("For the children")
        bring()
        compose.await(BROUGHT)
        assertEquals(listOf("""podcasts.bringList {"library":"for-the-children"}"""), brought())
        assertArrayEquals(LIST, core.given)
        compose.onNodeWithText("Subscribe to a podcast").assertDoesNotExist()
        compose.onNodeWithText("Continue listening").assertIsDisplayed()

        val chooser = app.choosers.single()
        assertEquals(Intent.ACTION_OPEN_DOCUMENT, chooser.action)
        assertEquals("Few apps know the type of such a file.", "*/*", chooser.type)
    }

    @Test
    fun twoPressesOpenOneChooserAndNothingElseIsSentMeanwhile() {
        openSheet()
        compose.onNode(hasSetTextAction()).performTextInput(FEED)
        compose.press("Bring a list")
        compose.press("Bring a list")
        assertEquals(1, app.choosers.size)
        core.isAnswering = false
        app.pick(documents.add("overcast.opml", LIST))
        compose.await("Bringing…")
        assertTrue("A screen reader says it.", SemanticsProperties.LiveRegion in button("Bringing…").fetchSemanticsNode().config)
        button("Bringing…").performClick()
        subscribe.assertIsNotEnabled()
        compose.onNode(hasSetTextAction()).performImeAction()
        compose.waitForIdle()
        assertEquals(1, app.choosers.size)
        assertEquals(1, brought().size)
        assertEquals(null, core.last("podcasts.subscribe"))
        core.isAnswering = true
        compose.await(BROUGHT)
    }

    @Test
    fun noListIsBroughtWhileAnAddressIsOnItsWay() {
        openSheet()
        core.isAnswering = false
        compose.onNode(hasSetTextAction()).performTextInput(FEED)
        compose.onNode(hasSetTextAction()).performImeAction()
        compose.await("Subscribing…")
        button("Bring a list").assertIsNotEnabled()
    }

    @Test
    fun aRefusalStandsBelowTheButtonAndAnotherFileCanFollow() {
        core.refuse("podcasts.bringList", NO_LIST, "no_list", 422)
        openSheet()
        bring()
        compose.await(NO_LIST)
        assertEquals("The address is not what is wrong.", null, compose.onNode(hasSetTextAction()).fetchSemanticsNode().config.getOrNull(SemanticsProperties.Error))
        subscribe.assertIsEnabled()

        core.answer("podcasts.bringList") { """{"message":"$BROUGHT"}""" }
        bring("pocketcasts.opml")
        compose.await(BROUGHT)
        assertEquals(2, brought().size)
    }

    @Test
    fun ofAFileThatIsTooLargeNoMoreIsReadThanTellsThat() {
        openSheet()
        val film = documents.add("film.mkv")
        val pickWith = { size: Long ->
            RandomAccessFile(documents.file("film.mkv"), "rw").use { it.setLength(size) }
            compose.press("Bring a list")
            app.pick(film)
        }
        pickWith(20L * 1024 * 1024)
        compose.await(TOO_LARGE)
        assertEquals(4 * 1024 * 1024 + 1, core.given?.size)
        pickWith(4L * 1024 * 1024)
        compose.await(BROUGHT)
        assertEquals(4 * 1024 * 1024, core.given?.size)
    }

    @Test
    fun aFileThatCannotBeReadSaysSo() {
        open()
        for (failure in listOf(null, SecurityException("It is not for this app any more."), IllegalStateException("The other app has a fault."))) {
            documents.failure = failure
            compose.press("Subscribe")
            compose.press("Bring a list")
            app.pick(documents.addressOf("gone.opml"))
            compose.await(UNREADABLE)
            compose.press("Cancel")
            compose.awaitGone(UNREADABLE)
        }
    }

    @Test
    fun aDeviceWithoutAChooserSaysSo() {
        app.hasChooser = false
        openSheet()
        compose.press("Bring a list")
        compose.await(NO_CHOOSER)
        app.hasChooser = true
        bring()
        compose.await(BROUGHT)
    }

    @Test
    fun whoeverLeavesTheChooserFindsTheSheetAsItWas() {
        openSheet()
        compose.onNode(hasSetTextAction()).performTextInput(FEED)
        compose.press("Bring a list")
        app.pick(null)
        compose.waitForIdle()
        button("Bring a list").assertIsEnabled()
        compose.onNodeWithText(FEED).assertIsDisplayed()
        assertEquals(emptyList<String>(), brought())
    }

    @Test
    fun nobodyHearsOfAListAfterCancel() {
        openSheet()
        core.isAnswering = false
        bring()
        compose.await("Bringing…")
        compose.press("Cancel")
        compose.awaitGone("Subscribe to a podcast")
        core.isAnswering = true
        compose.waitForIdle()
        compose.onNodeWithText(BROUGHT).assertDoesNotExist()
    }

    @Test
    fun anActivityThatIsMadeAgainGetsTheFileAndTheAnswer() {
        core.serveSubscriptions("Podcasts", "For the children")
        openSheet()
        compose.press("For the children")
        compose.press("Bring a list")
        core.isAnswering = false
        android.emulateSavedInstanceStateRestore()
        app.pick(documents.add("overcast.opml", LIST))
        compose.await("Bringing…")
        android.emulateSavedInstanceStateRestore()
        compose.await("Bringing…")
        compose.onNodeWithText("For the children").assertIsSelected()
        core.isAnswering = true
        compose.await(BROUGHT)
        compose.onNodeWithText("Subscribe to a podcast").assertDoesNotExist()
        assertEquals(listOf("""podcasts.bringList {"library":"for-the-children"}"""), brought())
    }

    @Test
    fun aFileThatComesAfterAndroidHasEndedTheAppWaitsForTheLibraries() {
        core.serveSubscriptions("Podcasts", "For the children")
        openSheet()
        compose.press("For the children")
        compose.press("Bring a list")
        val next = TestApp().also { SampleListening(it.core).into(it) }
        next.core.serveSubscriptions("Podcasts", "For the children")
        next.core.beSlow()
        next.awaitChooserOf(app)
        next.pick(documents.add("overcast.opml", LIST))
        shown = next
        android.emulateSavedInstanceStateRestore()
        compose.await("Address of the podcast")
        assertEquals(emptyList<String>(), brought(next))
        next.core.slow.forEach(next.core::arrive)
        compose.await(BROUGHT)
        assertEquals(listOf("""podcasts.bringList {"library":"for-the-children"}"""), brought(next))
    }

    @Test
    fun aLineSaysWhatIsStillToComeAndStopEndsIt() {
        core.serveSubscriptions("Podcasts", waiting = 32)
        open()
        compose.await("32 podcasts of your list are still to come.")
        compose.pressTab("All shows")
        compose.onNodeWithText("32 podcasts of your list are still to come.").assertIsDisplayed()
        core.serveSubscriptions("Podcasts", waiting = 1)
        core.changed()
        compose.await("1 podcast of your list is still to come.")

        core.isAnswering = false
        compose.press("Stop")
        compose.press("Stop")
        assertEquals(listOf("""podcasts.endList {"part":"waiting"}"""), ended())
        core.isAnswering = true
        core.serveSubscriptions("Podcasts")
        core.changed()
        compose.awaitGone("1 podcast of your list is still to come.")
        compose.onNodeWithText("Stop").assertDoesNotExist()
    }

    @Test
    fun aStopThatFailsIsToldAndTheLineStays() {
        core.serveSubscriptions("Podcasts", waiting = 4)
        core.refuse("podcasts.endList", "The server cannot be reached.")
        open()
        compose.press("Stop")
        compose.await("The server cannot be reached.")
        compose.onNodeWithText("4 podcasts of your list are still to come.").assertIsDisplayed()
    }

    @Test
    fun theSheetNamesWhatCouldNotBeAddedAndItsNoteGoes() {
        core.serveSubscriptions("Podcasts", waiting = 2, refused = REFUSED)
        openAllShows()
        compose.onNodeWithText("2 podcasts of your list are still to come.").assertIsDisplayed()
        compose.onNodeWithText("3 podcasts of your list could not be added.").assertIsDisplayed()
        compose.press("Show them")
        compose.await("Podcasts that could not be added")
        compose.onNode(hasText("Night Ferry") and hasText(SampleListening.NO_PODCAST)).assertIsDisplayed()
        compose.onNode(hasText("Salt and Rope") and hasText(NO_ANSWER)).assertIsDisplayed()
        compose.press("Close")
        compose.awaitGone("Podcasts that could not be added")
        assertEquals(emptyList<String>(), ended())

        compose.press("Show them")
        compose.press("Remove this note")
        compose.awaitGone("Podcasts that could not be added")
        assertEquals(listOf("""podcasts.endList {"part":"refused"}"""), ended())
    }

    @Test
    fun aNoteThatGoesElsewhereClosesItsSheetAndTheNextOneDoesNotOpenIt() {
        core.serveSubscriptions("Podcasts", refused = REFUSED.take(1))
        open()
        compose.press("Show it")
        compose.await("Podcasts that could not be added")
        android.emulateSavedInstanceStateRestore()
        compose.await("Podcasts that could not be added")
        core.serveSubscriptions("Podcasts")
        core.changed()
        compose.awaitGone("Podcasts that could not be added")
        core.serveSubscriptions("Podcasts", refused = REFUSED)
        core.changed()
        compose.await("3 podcasts of your list could not be added.")
        compose.onNodeWithText("Podcasts that could not be added").assertDoesNotExist()
    }

    @Test
    fun aPageWithoutPodcastsSaysWhatBecomesOfTheList() {
        core.serveNoPodcasts()
        core.serveSubscriptions("Podcasts", waiting = 32, canExport = false)
        open()
        compose.await("32 podcasts of your list are still to come.")
        compose.onNodeWithText("Subscribe to a podcast with its address.").assertIsDisplayed()
        compose.pressTab("All shows")
        compose.onNodeWithText("32 podcasts of your list are still to come.").assertIsDisplayed()
        compose.onNodeWithText("Subscribe to a podcast with its address.").assertIsDisplayed()
    }

    /** Whether Android tells a screen reader of changes in the line that begins with these [words]. */
    private fun isSaid(words: String): Boolean {
        compose.waitForIdle()
        val node = compose.onNode(hasText(words, substring = true)).fetchSemanticsNode()
        val info = compose.runOnIdle { (node.root as ViewRootForTest).view.accessibilityNodeProvider.createAccessibilityNodeInfo(node.id) }
        return checkNotNull(info).liveRegion == View.ACCESSIBILITY_LIVE_REGION_POLITE
    }

    @Test
    fun aScreenReaderHearsOfALineThatComesOrGoesAndNotOfEachPodcast() {
        shadowOf(compose.activity.getSystemService(AccessibilityManager::class.java)).run {
            setEnabledAccessibilityServiceList(listOf(AccessibilityServiceInfo()))
            setEnabled(true)
        }
        core.serveNoPodcasts()
        open()
        compose.await("Subscribe to a podcast with its address.")
        val change = { waiting: Int, refused: Int ->
            core.serveSubscriptions("Podcasts", waiting = waiting, refused = REFUSED.take(refused))
            core.changed()
            compose.waitForIdle()
        }
        val wait = { compose.mainClock.advanceTimeBy(1_100) }
        change(32, 0)
        assertTrue(isSaid("32 podcasts"))
        wait()
        assertFalse(isSaid("32 podcasts"))
        change(31, 0)
        assertFalse(isSaid("31 podcasts"))
        SampleListening(core).into(app)
        change(30, 0)
        compose.await("Continue listening")
        assertFalse("The page has podcasts now, and the line is in another place of it.", isSaid("30 podcasts"))
        compose.pressTab("All shows")
        assertFalse(isSaid("30 podcasts"))
        change(29, 1)
        assertTrue(isSaid("1 podcast of your list could"))
        wait()
        change(1, 3)
        assertFalse(isSaid("3 podcasts"))
        change(0, 3)
        assertTrue("How many they are in the end", isSaid("3 podcasts"))
    }

    private fun saved() = core.calls.count { it.startsWith("podcasts.exportList ") }

    @Test
    fun theSubscriptionsGoToTheFileThatSomebodyChooses() {
        core.files["podcasts.exportList"] = LIST
        openAllShows()
        core.isAnswering = false
        compose.press("Save my subscriptions")
        compose.press("Save my subscriptions")
        val chooser = app.choosers.single()
        assertEquals(Intent.ACTION_CREATE_DOCUMENT, chooser.action)
        assertEquals("podcasts.opml", chooser.getStringExtra(Intent.EXTRA_TITLE))
        // The chosen file is one that was there before and is longer.
        val before = ByteArray(LIST.size * 3) { 'x'.code.toByte() }
        app.pick(documents.add("podcasts.opml", before))
        compose.waitUntil { saved() == 1 }
        assertArrayEquals("It stays until there is something else for it.", before, documents.file("podcasts.opml").readBytes())
        core.isAnswering = true
        compose.waitUntil { documents.file("podcasts.opml").readBytes().contentEquals(LIST) }
        compose.onNodeWithText(NOT_SAVED).assertDoesNotExist()
    }

    @Test
    fun whatCannotBeSavedIsToldAndLeavesNoEmptyFile() {
        openAllShows()
        compose.press("Save my subscriptions")
        app.pick(documents.add("podcasts.opml"))
        compose.await(NOT_SAVED)
        assertFalse(documents.file("podcasts.opml").exists())
        compose.awaitGone(NOT_SAVED)

        compose.press("Save my subscriptions")
        app.pick(documents.add("podcasts.opml", LIST))
        compose.await(NOT_SAVED)
        assertArrayEquals("An older file is still there.", LIST, documents.file("podcasts.opml").readBytes())
        compose.awaitGone(NOT_SAVED)

        core.files["podcasts.exportList"] = LIST
        documents.failure = UnsupportedOperationException("The other app has a fault.")
        compose.press("Save my subscriptions")
        app.pick(documents.addressOf("podcasts.opml"))
        compose.await(NOT_SAVED)
    }

    @Test
    fun nothingIsSavedWithoutAChooserOrAChosenFile() {
        openAllShows()
        compose.press("Save my subscriptions")
        app.pick(null)
        app.hasChooser = false
        compose.press("Save my subscriptions")
        compose.await(NO_CHOOSER)
        assertEquals(0, saved())
    }

    @Test
    fun theChosenFileIsFilledAfterAndroidHasEndedTheApp() {
        openAllShows()
        compose.press("Save my subscriptions")
        val next = TestApp().also { SampleListening(it.core).into(it) }
        next.core.files["podcasts.exportList"] = LIST
        next.awaitChooserOf(app)
        next.pick(documents.add("podcasts.opml"))
        shown = next
        android.emulateSavedInstanceStateRestore()
        compose.waitUntil { documents.file("podcasts.opml").readBytes().contentEquals(LIST) }
    }

    @Test
    fun onlyAMemberWithSubscriptionsSavesThemAndOnlyOnThePageOfAllShows() {
        open()
        compose.await("Continue listening")
        compose.onNodeWithText("Save my subscriptions").assertDoesNotExist()
        compose.pressTab("All shows")
        compose.await("Save my subscriptions")
        core.serveSubscriptions("Podcasts", canExport = false)
        core.changed()
        compose.awaitGone("Save my subscriptions")
    }

    private companion object {
        val LIST = """<opml version="2.0"><body><outline type="rss" text="Night Ferry" xmlUrl="https://night-ferry.baander.app/feed"/></body></opml>""".toByteArray()
        const val NO_LIST = "This is no list of podcasts. Look for an export as OPML in the other app."
        const val NO_CHOOSER = "No app on this device can choose a file."
        const val NOT_SAVED = "Your subscriptions could not be saved. Try again."
    }
}
