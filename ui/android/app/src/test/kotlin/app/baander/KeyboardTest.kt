package app.baander

import android.view.KeyEvent
import android.view.View
import androidx.activity.ComponentActivity
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.requestFocus
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.listening.SampleListening
import app.baander.listening.SampleListening.Companion.NO_ANSWER
import app.baander.listening.SampleListening.Companion.REFUSED
import app.baander.listening.SampleListening.Companion.serveSubscriptions
import app.baander.notifications.SampleNotifications
import app.baander.playing.SamplePlaying
import app.baander.playing.SamplePlaying.showDevices
import app.baander.playing.SamplePlaying.showSong
import app.baander.reading.SampleReading
import app.baander.tv.Remote
import app.baander.viewing.SampleFilm
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.ExternalResource
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The app on a phone and a tablet with a keyboard and without a finger. */
@RunWith(RobolectricTestRunner::class)
class KeyboardTest {
    @get:Rule(order = 0)
    val noFinger = object : ExternalResource() {
        override fun before() = InstrumentationRegistry.getInstrumentation().setInTouchMode(false)
    }

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also(SampleLibrary::into)
    private val core = app.core
    private val keys = Remote(compose)
    private val focused get() = keys.focused

    private val film = SampleFilm(core)

    private fun open() {
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.awaitPictures(app.grethe.covers)
    }

    private fun press(code: Int, isShift: Boolean = false) = compose.pressKey(code, isShift)

    private fun tab() = press(KeyEvent.KEYCODE_TAB)
    private fun enter() = press(KeyEvent.KEYCODE_ENTER)
    private fun giveFocusTo(label: String) = compose.onAllNodes((hasText(label) or hasContentDescription(label)) and hasClickAction()).onFirst().requestFocus()

    /** The names of all that has the focus in turn, until it is back at the first. */
    private fun round(): List<String> {
        val first = focused to keys.bounds
        return generateSequence(first) { tab(); (focused to keys.bounds).takeIf { it != first } }.take(60).map { it.first }.toList()
    }

    @Test
    @Config(qualifiers = PHONE)
    fun anAlbumOpensWithTheFocusAndBackReturnsToItsCover() {
        open()
        compose.pressTab("Albums")
        giveFocusTo("Glass Harbour")
        enter()
        compose.await("Salt on the Windowpane")
        assertEquals("Back", focused)
        giveFocusTo("Boats We Didn’t Take")
        keys.back()
        compose.await("Ferry Hours")
        assertTrue(focused, focused.startsWith("Glass Harbour"))
    }

    @Test
    @Config(qualifiers = TABLET)
    fun theSidebarKeepsTheFocusThatItHas() {
        open()
        giveFocusTo("Low Tide Radio")
        enter()
        compose.await("Antenna Hill")
        giveFocusTo("Movies")
        enter()
        compose.await("Continue watching")
        assertEquals("Movies", focused)
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theMenuOfASongOpensAndItsSheetKeepsTheFocusAndGivesItBack() {
        open()
        compose.pressTab("Songs")
        giveFocusTo("Antenna Hill")
        for (openMenu in listOf({ press(KeyEvent.KEYCODE_MENU) }, { press(KeyEvent.KEYCODE_F10, isShift = true) })) {
            openMenu()
            assertEquals("Play next", focused)
            press(KeyEvent.KEYCODE_ESCAPE)
            assertTrue(focused, focused.startsWith("Antenna Hill"))
        }
        press(KeyEvent.KEYCODE_MENU)
        press(KeyEvent.KEYCODE_DPAD_DOWN)
        press(KeyEvent.KEYCODE_DPAD_DOWN)
        assertEquals("Add to playlist…", focused)
        enter()
        compose.await("Train home")
        assertEquals(listOf("New playlist", "Sunday, slowly | 5 songs", "Train home | 4 songs"), round())
        press(KeyEvent.KEYCODE_ESCAPE)
        compose.awaitGone("Train home")
        assertTrue(focused, focused.startsWith("Antenna Hill"))
    }

    private fun turnOnTheMessagesOfAShow() {
        SampleListening(core).into(app)
        open()
        giveFocusTo("Podcasts")
        enter()
        compose.await("Continue listening")
        giveFocusTo("All shows")
        enter()
        compose.await("Order: Title")
        giveFocusTo("Harbour Talk")
        enter()
        compose.await("Words of a title")
        giveFocusTo("Speed: 1.25×")
        tab()
        assertTrue(focused, focused.startsWith("Tell me about new episodes"))
        enter()
        compose.onNodeWithText("Tell me about new episodes").assertIsOn()
        assertEquals("""{"showId":"harbour-talk","notify":true}""", core.last("podcasts.setMessages"))
        assertTrue(focused, focused.startsWith("Tell me about new episodes"))
        tab()
        assertTrue(focused, focused.startsWith("The winter that the bay froze"))
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theMessagesOfAShowTurnOnWithAKey() = turnOnTheMessagesOfAShow()

    @Test
    @Config(qualifiers = TABLET)
    fun theMessagesOfAShowTurnOnWithAKeyOnATablet() = turnOnTheMessagesOfAShow()

    @Test
    @Config(qualifiers = PHONE)
    fun theSheetForANewPodcastBeginsInItsFieldAndGivesTheFocusBack() {
        SampleListening(core).into(app)
        open()
        giveFocusTo("Podcasts")
        enter()
        compose.await("Continue listening")
        giveFocusTo("Subscribe")
        enter()
        compose.await("Address of the podcast")
        assertEquals(listOf("Address of the podcast | https://", "Bring a list", "Cancel", "Subscribe"), round())
        press(KeyEvent.KEYCODE_ESCAPE)
        compose.awaitGone("Address of the podcast")
        assertEquals("Subscribe", focused)
    }

    private val notifications = SampleNotifications(core)

    /** From the library to the settings, whose first entry leads to the notifications. */
    private fun openNotifications(settings: String) {
        SampleListening(core).into(app)
        notifications.serve()
        open()
        giveFocusTo(settings)
        enter()
        compose.await("Appearance")
        // The sidebar of a tablet keeps the focus, and the page follows its last entry.
        if (focused == "Account and settings") tab()
        assertEquals("Back", focused)
        tab()
        assertEquals("Notifications | 2 unread", focused)
        enter()
        compose.await("Party invitation")
        assertEquals("Back", focused)
    }

    private fun theNotificationsAreReachedReadAndDeleted() {
        val titles = listOf("Harbour Talk", "Party invitation", "Atlas of Small Inventions", "Library scan completed", "Passkey registered")
        val first = listOf("Back", "Choose notifications", "Mark all as read") + titles
        assertEquals(first, round().map { it.substringBefore(" | ") }.take(first.size))

        // The episode, and back to its notification.
        giveFocusTo("Harbour Talk")
        enter()
        compose.await("This episode has no notes.")
        keys.back()
        compose.await("Party invitation")
        assertTrue(focused, focused.startsWith("Harbour Talk"))

        // The next one has the place and the focus of one that is deleted, and the one before it at the end.
        press(KeyEvent.KEYCODE_MENU)
        assertEquals("Delete", focused)
        enter()
        compose.awaitGone("The winter that the bay froze")
        assertTrue(focused, focused.startsWith("Party invitation"))
        giveFocusTo("Passkey registered")
        press(KeyEvent.KEYCODE_F10, isShift = true)
        enter()
        compose.awaitGone("Passkey registered")
        assertTrue(focused, focused.startsWith("Library scan completed"))
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theNotificationsAreReachedReadAndDeletedWithKeys() {
        openNotifications("Settings")
        theNotificationsAreReachedReadAndDeleted()
    }

    @Test
    @Config(qualifiers = TABLET)
    fun theNotificationsAreReachedReadAndDeletedWithKeysOnATablet() {
        openNotifications("Account and settings")
        theNotificationsAreReachedReadAndDeleted()
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theButtonThatMarksAllAsReadHandsTheFocusOnWhenItGoes() {
        openNotifications("Settings")
        giveFocusTo("Mark all as read")
        enter()
        compose.awaitGone("Mark all as read")
        assertTrue(focused, focused.startsWith("Harbour Talk"))
    }

    private fun theKindsAreChosen() {
        giveFocusTo("Choose notifications")
        enter()
        compose.await("New episodes")
        assertEquals("Back", focused)
        val switches = listOf("New episodes", "Invitations", "Library scans").flatMap { kind -> listOf("In the app", "Push", "Email").map { "$it, $kind" } } +
            listOf("Push, Security", "Email, Security")
        // Each has the words that stand on it, and a name that says of which kind it is.
        assertEquals(listOf("Back") + switches, round().map { it.substringAfter(" | ") }.take(1 + switches.size))
        giveFocusTo("Email, Invitations")
        press(KeyEvent.KEYCODE_SPACE)
        compose.onNodeWithContentDescription("Email, Invitations").assertIsOn()
        assertEquals("""{"kind":"party","channel":"email","isOn":true}""", core.last("notifications.setKind"))
        assertEquals("Email | Email, Invitations", focused)
        keys.back()
        compose.await("Party invitation")
        assertEquals("Choose notifications", focused)
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theKindsOfNotificationsAreChosenWithKeys() {
        openNotifications("Settings")
        theKindsAreChosen()
    }

    @Test
    @Config(qualifiers = TABLET)
    fun theKindsOfNotificationsAreChosenWithKeysOnATablet() {
        openNotifications("Account and settings")
        theKindsAreChosen()
    }

    private fun openPodcasts(waiting: Int, refused: List<Pair<String, String>>) {
        SampleListening(core).into(app)
        core.serveSubscriptions("Podcasts", waiting = waiting, refused = refused)
        open()
        giveFocusTo("Podcasts")
        enter()
        compose.await("Continue listening")
    }

    @Test
    @Config(qualifiers = PHONE)
    fun aLineThatGoesGivesTheFocusToWhatFollowsIt() {
        openPodcasts(waiting = 2, REFUSED)
        giveFocusTo("Stop")
        enter()
        core.serveSubscriptions("Podcasts", refused = REFUSED)
        core.changed()
        compose.awaitGone("Stop")
        assertEquals("Show them", focused)

        enter()
        compose.await("Podcasts that could not be added")
        assertEquals(listOf("Close", "Remove this note"), round())
        tab()
        enter()
        compose.awaitGone("Podcasts that could not be added")
        assertEquals("Show them", focused)
        core.serveSubscriptions("Podcasts")
        core.changed()
        compose.awaitGone("Show them")
        assertTrue(focused, focused.startsWith("Ropes"))
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theArrowsScrollALongListOfWhatCouldNotBeAdded() {
        openPodcasts(waiting = 0, (1..40).map { "Podcast $it" to NO_ANSWER })
        giveFocusTo("Show them")
        enter()
        compose.await("Podcast 1")
        press(KeyEvent.KEYCODE_DPAD_UP)
        assertEquals("", focused)
        compose.onNodeWithText("Podcast 40").assertDoesNotExist()
        var presses = 0
        while (focused.isEmpty() && presses < 60) {
            press(KeyEvent.KEYCODE_DPAD_DOWN)
            presses++
        }
        assertEquals("Close", focused)
        assertTrue("$presses presses", presses > 10)
        compose.onNodeWithText("Podcast 40").assertIsDisplayed()
    }

    @Test
    @Config(qualifiers = PHONE)
    fun thePageOfWhatPlaysHasTheFocusForItselfAndGivesItBack() {
        core.showSong()
        open()
        compose.onNode(SamplePlaying.strip).requestFocus()
        enter()
        compose.await("From Glass Harbour")
        assertEquals("Close", focused)
        val all = round()
        assertEquals(listOf("Close", "Play on another device", "Favorite", "Position", "Shuffle", "Previous", "Pause", "Next", "Repeat", "Artwork", "Queue", "Lyrics"), all)
        keys.back()
        compose.awaitGone("From Glass Harbour")
        assertTrue(focused, focused.startsWith("Glass Harbour"))
        tab()
        assertEquals("Pause", focused)
    }

    @Test
    @Config(qualifiers = UPRIGHT_TABLET)
    fun aPanelOverThePageHasTheFocusAndNothingBelowItGetsIt() {
        core.showSong()
        open()
        giveFocusTo("Queue")
        enter()
        compose.await("From Glass Harbour")
        assertEquals("Queue", focused)
        val all = round()
        assertTrue("$all", "Lyrics" in all && all.any { it.startsWith("Salt on the Windowpane") } && "Repeat" in all && "Playlists" in all)
        assertFalse("$all", all.any { it.startsWith("Low Tide Radio") })
        giveFocusTo("Salt on the Windowpane")
        keys.back()
        compose.awaitGone("From Glass Harbour")
        assertEquals("Queue", focused)
        assertFalse(compose.onAllNodes(hasText("Queue") and isSelectable()).fetchSemanticsNodes().isNotEmpty())
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theChoicesOfAFilmHaveTheFocusAndGiveItBack() {
        open()
        film.tell()
        compose.await("Fill the screen")
        giveFocusTo("Quality")
        enter()
        compose.await("1080p")
        assertEquals("Auto | Direct play", focused)
        val all = round()
        assertTrue("$all", "1080p" in all && "Back" in all)
        assertFalse("$all", "Pause" in all || "Fill the screen" in all)
        giveFocusTo("720p")
        keys.back()
        compose.awaitGone("1080p")
        assertTrue(focused, focused.startsWith("Quality"))
    }

    @Test
    @Config(qualifiers = TURNED_PHONE)
    fun aKeyBringsTheControlsOfAFilmBack() {
        open()
        film.tell()
        compose.await("A Light on Skerry Nine")
        giveFocusTo("Forward 10 seconds")
        val isShown = { compose.onAllNodes(hasContentDescription("Forward 10 seconds")).fetchSemanticsNodes().isNotEmpty() }
        compose.mainClock.advanceTimeBy(5_000)
        compose.waitForIdle()
        assertFalse(isShown())
        assertEquals("A Light on Skerry Nine", focused)
        tab()
        assertTrue(isShown())
        val all = round()
        assertTrue("$all", all.containsAll(listOf("Back", "Pause", "Position", "Quality", "Back to the page")))
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theKeysTurnThePagesOfAnIssueAndTabBringsItsControlsBack() {
        SampleReading(core).into(app)
        open()
        compose.press("Reading")
        giveFocusTo("Harbour Weekly")
        enter()
        compose.await("of 64")
        assertEquals("Page 12 of 64", focused)
        press(KeyEvent.KEYCODE_DPAD_RIGHT)
        assertEquals("Page 13 of 64", focused)
        val isShown = { compose.onAllNodes(hasContentDescription("Next page")).fetchSemanticsNodes().isNotEmpty() }
        val rest = {
            compose.mainClock.advanceTimeBy(4_000)
            compose.waitForIdle()
        }
        rest()
        assertFalse(isShown())
        press(KeyEvent.KEYCODE_DPAD_RIGHT)
        assertEquals("Page 14 of 64", focused)
        assertFalse(isShown())

        tab()
        assertTrue(isShown())
        val controls =
            listOf("Back", "Bookmark page 14", "Pages and bookmarks", "View", "Previous page", "Next page", "Page", "Page number")
        assertEquals(listOf("Page 14 of 64") + controls, round())
        giveFocusTo("Next page")
        rest()
        assertTrue("They stay while one of them has the focus.", isShown())
        enter()
        compose.await("15")
        assertEquals("Next page", focused)

        // Over the pages the search has the focus for itself, and gives it back to them.
        giveFocusTo("Pages and bookmarks")
        enter()
        giveFocusTo("Search")
        enter()
        val inPanel = listOf("Words on the pages", "Search the pages", "harbour", "the ferry quay", "Forget these searches", "Pages", "Bookmarks", "Search", "Close")
        assertEquals(inPanel, round().map { it.substringBefore(" | ") })
        keys.back()
        assertEquals("Page 15 of 64", focused)
        keys.back()
        assertTrue(focused, focused.startsWith("Harbour Weekly"))
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theSpaceBarPlaysAndPausesUnlessItIsTyped() {
        core.showSong()
        open()
        val space = { action: Int, repeats: Int ->
            compose.runOnIdle { app.grethe.takes(KeyEvent(0, 0, action, KeyEvent.KEYCODE_SPACE, repeats), compose.activity.currentFocus) }
        }
        giveFocusTo("Low Tide Radio")
        assertTrue(space(KeyEvent.ACTION_DOWN, 0))
        assertTrue(space(KeyEvent.ACTION_DOWN, 1))
        assertTrue(space(KeyEvent.ACTION_UP, 0))
        assertEquals(1, core.calls.count { it.startsWith("playback.toggle") })

        // The tests of Compose give a text field no connection to a keyboard, so its view does not say that it takes text.
        val typing = object : View(compose.activity) { override fun onCheckIsTextEditor() = true }
        assertFalse(app.grethe.takes(KeyEvent(KeyEvent.ACTION_DOWN, KeyEvent.KEYCODE_SPACE), typing))
        assertEquals(1, core.calls.count { it.startsWith("playback.toggle") })

        film.tell()
        compose.await("Fill the screen")
        assertTrue(space(KeyEvent.ACTION_DOWN, 0))
        assertTrue(core.last("playback.pause") != null)
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theSpaceBarPressesWhileNothingPlays() {
        core.show("playback", """{"kind":"","playing":false}""")
        open()
        giveFocusTo("Low Tide Radio")
        assertFalse(compose.runOnIdle { app.grethe.takes(KeyEvent(KeyEvent.ACTION_DOWN, KeyEvent.KEYCODE_SPACE), compose.activity.currentFocus) })
        press(KeyEvent.KEYCODE_SPACE)
        compose.await("Antenna Hill")
    }

    @Test
    @Config(qualifiers = TABLET)
    fun theSeekBarTheDevicesAndASongWorkWithoutAFinger() {
        core.showSong()
        core.showDevices()
        open()
        giveFocusTo("Play on another device")
        enter()
        compose.await("Living room TV")
        assertTrue(focused, focused.startsWith("This tablet"))
        press(KeyEvent.KEYCODE_ESCAPE)
        assertEquals("Play on another device", focused)
        compose.onNodeWithContentDescription("Position").requestFocus()
        press(KeyEvent.KEYCODE_DPAD_RIGHT)
        compose.waitUntil { core.last("playback.seek") != null }
        assertTrue(core.last("playback.seek").orEmpty(), "72" in core.last("playback.seek").orEmpty())
        compose.press("Songs")
        giveFocusTo("After the Frost")
        enter()
        compose.waitUntil { core.last("queue.start") != null }
    }

    private val reading = SampleReading(core)

    /** Opens the issue that was left at page 12. */
    private fun openIssue() {
        reading.into(app)
        open()
        giveFocusTo("Reading")
        enter()
        compose.await("Continue reading")
        giveFocusTo("Harbour Weekly")
        enter()
        awaitPages("Page 12 of 64")
    }

    /** The same with the panel that a key has opened. */
    private fun openPanel() {
        openIssue()
        press(KeyEvent.KEYCODE_O)
        assertEquals("Page 12", focused)
    }

    private fun awaitPages(shown: String) =
        compose.waitUntil(shown, 10_000) { compose.onAllNodesWithContentDescription(shown).fetchSemanticsNodes().isNotEmpty() }

    @Test
    @Config(qualifiers = PHONE)
    fun theKeysOfTheReaderWorkInItsPanelToo() {
        openPanel()
        press(KeyEvent.KEYCODE_B)
        assertEquals("Page 12, bookmarked", focused)
        press(KeyEvent.KEYCODE_DPAD_LEFT)
        enter()
        awaitPages("Page 11 of 64")
        press(KeyEvent.KEYCODE_DEL)
        awaitPages("Page 12 of 64, bookmarked")
        press(KeyEvent.KEYCODE_DEL)
        assertEquals("No jump is left.", 0, compose.onAllNodes(hasText("Back to page", substring = true)).fetchSemanticsNodes().size)

        // A second press of the key closes the panel, and Back does so before it leaves the issue.
        for (close in listOf({ press(KeyEvent.KEYCODE_O) }, keys::back)) {
            press(KeyEvent.KEYCODE_O)
            assertEquals("Page 12, bookmarked", focused)
            close()
            assertEquals("Page 12 of 64, bookmarked", focused)
        }
        keys.back()
        compose.await("Continue reading")
    }

    /** Whether a ring runs along the left edge of the window. */
    private fun hasRingAroundThePages(): Boolean {
        compose.waitForIdle()
        val picture = compose.pictureOfTop()
        val at = (3 * compose.density.density).toInt()
        val heights = picture.height / 4..picture.height / 2
        return heights.count { Color(picture.getPixel(at, it)) in RINGS } > heights.count() / 2
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theRingAroundThePagesIsForTheTabKeyAndGoesWhenSomebodyReadsOn() {
        openIssue()
        assertFalse("Nobody has used the key.", hasRingAroundThePages())
        fun toThePages() = generateSequence { tab().let { focused } }.take(60).first { it.startsWith("Page ") && it.endsWith(" of 64") }
        assertEquals("Page 12 of 64", toThePages())
        assertTrue(hasRingAroundThePages())
        compose.mainClock.advanceTimeBy(4_000)
        compose.waitForIdle()
        assertFalse(compose.onAllNodes(hasContentDescription("Next page")).fetchSemanticsNodes().isNotEmpty())
        assertTrue("It stays when the bars go.", hasRingAroundThePages())
        press(KeyEvent.KEYCODE_DPAD_RIGHT)
        assertEquals("Page 13 of 64", focused)
        assertFalse(hasRingAroundThePages())

        // The key that closes the panel brings the focus back to them, too.
        press(KeyEvent.KEYCODE_O)
        keys.back()
        assertEquals("Page 13 of 64", focused)
        assertTrue(hasRingAroundThePages())
        press(KeyEvent.KEYCODE_DPAD_RIGHT)
        assertFalse(hasRingAroundThePages())
    }

    @Test
    @Config(qualifiers = TABLET)
    fun theFocusShowsWhereANewBookmarkWouldHang() {
        reading.into(app)
        open()
        compose.press("Reading")
        compose.press("Harbour Weekly")
        awaitPages("Pages 12 and 13 of 64")
        // The other buttons of this page are the next ones, so nothing but the outline can change below the edge of this one.
        fun corner(): List<Int> {
            compose.waitForIdle()
            val place = compose.onNodeWithContentDescription("Bookmark page 13").fetchSemanticsNode().boundsInRoot
            val picture = compose.pictureOfTop()
            return (place.left.toInt() + 12..place.right.toInt() - 12).map { picture.getPixel(it, place.top.toInt() + 16) }
        }
        val free = corner()
        giveFocusTo("Bookmark page 13")
        assertEquals("Bookmark page 13", focused)
        val outlined = corner()
        assertTrue(free != outlined)
        giveFocusTo("View")
        assertEquals(free, corner())
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theNoteOfANewBookmarkWaitsWhileItHasTheFocus() {
        openIssue()
        press(KeyEvent.KEYCODE_B)
        compose.await("Add a note")
        giveFocusTo("Add a note")
        compose.mainClock.advanceTimeBy(20_000)
        compose.waitForIdle()
        assertEquals("The bars have gone without it.", "Add a note", focused)
        assertEquals(null, core.last("reading.endNoteOffer"))
        press(KeyEvent.KEYCODE_PAGE_DOWN)
        assertEquals("The offer ends with its page.", "Page 13 of 64", focused)
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theKeysReachTheTextOfThePages() {
        openIssue()
        tab()
        giveFocusTo("View")
        enter()
        giveFocusTo("Read as text")
        enter()
        press(KeyEvent.KEYCODE_ESCAPE)
        assertEquals("The button that has opened the sheet.", "View", focused)
        press(KeyEvent.KEYCODE_PAGE_DOWN)
        assertEquals("""{"key":"pageDown","atStart":true,"atEnd":false}""", core.last("reading.press"))
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theMenuOfABookmarkOpensWithoutAFinger() {
        openPanel()
        giveFocusTo("Bookmarks")
        enter()
        val bookmark = "Bookmark, page 48, ${SampleReading.NOTE}"
        giveFocusTo(bookmark)
        press(KeyEvent.KEYCODE_MENU)
        assertEquals("Edit the note", focused)
        enter()
        tab()
        tab()
        assertEquals("Save", focused)
        tab()
        assertEquals("What takes the bookmark away comes last.", "Remove the bookmark", focused)
        press(KeyEvent.KEYCODE_TAB, isShift = true)
        enter()
        compose.awaitGone("Save")
        assertTrue(focused, focused.endsWith(bookmark))

        press(KeyEvent.KEYCODE_F10, isShift = true)
        press(KeyEvent.KEYCODE_DPAD_DOWN)
        assertEquals("Remove the bookmark", focused)
        enter()
        compose.waitUntil { core.last("reading.removeMark") != null }
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theKeysSelectWordsAndGoToTheBarOverThem() {
        openIssue()
        press(KeyEvent.KEYCODE_ENTER)
        press(KeyEvent.KEYCODE_DPAD_RIGHT)
        assertEquals("The arrows are for the words now.", "Page 12 of 64", focused)
        press(KeyEvent.KEYCODE_DPAD_RIGHT, isShift = true)
        assertEquals("""{"key":"right","extends":true}""", core.last("reading.press"))
        press(KeyEvent.KEYCODE_ENTER)
        assertEquals("Copy", focused)
        press(KeyEvent.KEYCODE_DPAD_RIGHT)
        assertEquals("Search this issue", focused)
        press(KeyEvent.KEYCODE_DPAD_RIGHT)
        assertEquals("Yellow highlight", focused)
        repeat(6) { press(KeyEvent.KEYCODE_DPAD_RIGHT) }
        assertEquals("The arrows stay in the bar.", "Note", focused)
        press(KeyEvent.KEYCODE_DPAD_LEFT)
        enter()
        compose.waitUntil { core.last("reading.highlight") == """{"color":"pink"}""" }
        assertEquals("Page 12 of 64", focused)

        // First the word cursor goes, and then the issue.
        keys.back()
        assertEquals("Page 12 of 64", focused)
        keys.back()
        compose.await("Continue reading")
    }

    @Test
    @Config(qualifiers = PHONE)
    fun tabReachesAHighlightAndEnterOpensItsBar() {
        reading.highlight(12, "blue", 0..2)
        openIssue()
        tab()
        assertEquals("Blue highlight, page 12, library opens its", focused)
        enter()
        assertEquals("Copy", focused)
        repeat(7) { press(KeyEvent.KEYCODE_DPAD_RIGHT) }
        assertEquals("Remove the highlight", focused)
        enter()
        compose.await("The highlight on page 12 was removed")
        assertEquals("Page 12 of 64", focused)
    }

    @Test
    @Config(qualifiers = PHONE)
    fun theLettersThatSomebodyTypesInTheReaderAreThoseOfTheField() {
        openPanel()
        giveFocusTo("Search")
        enter()
        compose.onNodeWithContentDescription("Words on the pages").requestFocus()
        for (key in listOf(KeyEvent.KEYCODE_B, KeyEvent.KEYCODE_O, KeyEvent.KEYCODE_O, KeyEvent.KEYCODE_DEL)) press(key)
        compose.onNodeWithContentDescription("Words on the pages").assertTextContains("bo")
        assertEquals(null, core.last("reading.setBookmark"))
        assertEquals(null, core.last("reading.goBack"))
    }

    private companion object {
        const val PHONE = "w412dp-h892dp-port-mdpi"
        const val TURNED_PHONE = "w892dp-h412dp-land-mdpi"
        const val TABLET = "w1280dp-h800dp-land-mdpi"
        const val UPRIGHT_TABLET = "w800dp-h1280dp-port-mdpi"
    }
}
