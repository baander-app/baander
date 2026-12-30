package app.baander.playing

import androidx.activity.ComponentActivity
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.hasTextExactly
import androidx.compose.ui.test.isSelected
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performCustomAccessibilityActionWithLabel
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeUp
import androidx.lifecycle.Lifecycle
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.endDragging
import app.baander.hold
import app.baander.playing.SamplePlaying.serveLyrics
import app.baander.playing.SamplePlaying.showDevices
import app.baander.playing.SamplePlaying.showFilm
import app.baander.playing.SamplePlaying.showQueue
import app.baander.playing.SamplePlaying.showSong
import app.baander.playing.SamplePlaying.showStation
import app.baander.playing.SamplePlaying.strip
import app.baander.press
import app.baander.pressTab
import app.baander.startDragging
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** What plays, here and on other devices of the person. */
@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class PlayingFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also(SampleLibrary::into)
    private val core = app.core

    private fun open() {
        compose.setContent { app.Content() }
        compose.await("Recently played")
    }

    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }

    private fun isPageOpen() = compose.onAllNodesWithContentDescription("Close").fetchSemanticsNodes().isNotEmpty()
    private fun openPage() {
        compose.onNode(strip).performClick()
        compose.waitForIdle()
        assertTrue(isPageOpen())
    }

    @Test
    fun noStripBeforeAnythingWasPlayedAndOneWithTheLastSongAfterARestart() {
        core.show("playback", """{"kind":"","playing":false}""")
        core.showDevices()
        open()
        compose.onNode(strip).assertDoesNotExist()

        core.showSong(isPlaying = false)
        compose.waitUntil { compose.onAllNodes(strip).fetchSemanticsNodes().isNotEmpty() }
        compose.onNode(strip).assertTextContains("Glass Harbour").assertTextContains("Lily Broberg")
        compose.onNodeWithContentDescription("Play").performClick()
        compose.waitUntil { core.last("playback.toggle") != null }
        // It stays on every page.
        compose.pressTab("Albums")
        compose.press("Ferry Hours")
        compose.await("First Boat")
        compose.onNodeWithContentDescription("Next").performClick()
        compose.waitUntil { core.last("playback.next") != null }
    }

    @Test
    fun aFilmStartsOnTheTvFromItsPageAndTheStripControlsItThere() {
        core.show("playback", """{"kind":""}""")
        core.showDevices()
        open()
        compose.press("Movies")
        compose.pressTab("All movies")
        compose.hold("The Lamp Keeper")
        compose.press("Play on…")
        core.answer("playback.startOn") {
            core.showDevices(more = ""","busy":true,"transfer":"preparing"""")
            "null"
        }
        compose.press("Living room TV")
        compose.await("Waiting for Living room TV…")
        assertEquals(
            """{"videoId":"video-lamp","titleKind":"movie","titleId":"lamp","title":"The Lamp Keeper","position":0.0,"device":"tv"}""",
            core.last("playback.startOn"),
        )

        core.showDevices(isTvActive = true)
        core.showFilm(isRemote = true)
        compose.await("On Living room TV")
        compose.awaitGone("Waiting for Living room TV…")
        compose.onNodeWithContentDescription("Next").assertDoesNotExist()
        compose.onNodeWithContentDescription("Pause").performClick()
        compose.waitUntil { core.last("playback.toggle") != null }
        assertEquals(null, core.last("video.open"))
    }

    @Test
    fun musicStartsOnAnotherDeviceWithTheSongsOfItsAlbum() {
        core.showDevices()
        open()
        compose.pressTab("Albums")
        compose.hold("Ferry Hours")
        compose.press("Play on…")
        compose.press("Study")
        compose.waitUntil { core.last("playback.startOn") != null }
        assertEquals("""{"sourceId":"source","name":"Name","tracks":[{"publicId":"album"}],"index":0,"notice":"","device":"study"}""", core.last("playback.startOn"))
    }

    @Test
    fun aMenuOffersOtherDevicesOnlyWhenThereAreAny() {
        core.showDevices(devices = SamplePlaying.PHONE + ""","active":true}""")
        open()
        compose.pressTab("Albums")
        compose.hold("Ferry Hours")
        compose.await("Add to queue")
        compose.onNodeWithText("Play on…").assertDoesNotExist()
    }

    @Test
    fun aRefusedStartOffersToPlayHereAnyway() {
        core.showDevices(isTvActive = true, more = ""","unconfirmed":true,"overridable":true""")
        core.showSong(isRemote = true, isPlaying = false)
        open()
        // As the core refuses each song that a person taps.
        val refuse = { count: Int ->
            core.showDevices(isTvActive = true, more = ""","unconfirmed":true,"overridable":true,"failures":$count,"message":"${SamplePlaying.UNCONFIRMED}"""")
        }
        refuse(1)
        compose.await(SamplePlaying.UNCONFIRMED)
        compose.mainClock.advanceTimeBy(20_000)
        compose.awaitGone(SamplePlaying.UNCONFIRMED)
        refuse(2)
        compose.await(SamplePlaying.UNCONFIRMED)
        compose.press("Play here anyway")
        compose.waitUntil { core.last("playback.playHereAnyway") != null }

        // The page and the list of devices offer it too.
        openPage()
        compose.onNodeWithText("Play here anyway").assertIsEnabled()
        compose.press("Play on another device")
        compose.await("Living room TV cannot be reached")
        compose.onNodeWithText("This phone").assertIsNotEnabled()
    }

    @Test
    fun aDeviceThatDeclinesLeavesTheMusicHereAndSaysSo() {
        core.showSong()
        core.showDevices()
        open()
        openPage()
        compose.press("Play on another device")
        core.answer("playback.moveTo") {
            core.showDevices(more = ""","busy":true,"transfer":"preparing"""")
            "null"
        }
        compose.press("Living room TV")
        compose.await("Waiting for Living room TV…")
        assertEquals("""{"device":"tv"}""", core.last("playback.moveTo"))
        core.showDevices(more = ""","failures":1,"message":"The destination declined."""")
        compose.await("The destination declined.")
        compose.awaitGone("Waiting for Living room TV…")
        compose.onNodeWithText("Play here anyway").assertDoesNotExist()
        compose.onNodeWithText("From Glass Harbour").assertExists()
    }

    @Test
    fun theListMovesPlaybackAndBringsItBack() {
        val cannot = SamplePlaying.STUDY.replace(""""compatible":true""", """"compatible":false""")
        core.showSong(isRemote = true)
        core.showDevices(isTvActive = true, devices = """${SamplePlaying.PHONE},"active":false},${SamplePlaying.TV},"active":true},$cannot""")
        open()
        openPage()
        compose.onNode(hasTextExactly("On Living room TV")).assertExists()
        compose.press("Play here")
        compose.waitUntil { core.calls.count { it.startsWith("playback.playHere ") } == 1 }
        compose.press("Play on another device")
        compose.await("Cannot play this")
        compose.onNodeWithText("Living room TV").assertIsSelected()
        compose.onNodeWithText("Study").assertIsNotEnabled()
        compose.press("This phone")
        compose.waitUntil { core.calls.count { it.startsWith("playback.playHere ") } == 2 }
    }

    @Test
    fun theVolumeKeysChangeAnotherDeviceOnly() {
        core.showSong()
        core.showDevices()
        open()
        assertFalse(compose.runOnUiThread { app.grethe.playing.changeVolume(0.05) })
        core.showSong(isRemote = true)
        core.showDevices(isTvActive = true)
        compose.await("On Living room TV")
        assertTrue(compose.runOnUiThread { app.grethe.playing.changeVolume(0.05) && app.grethe.playing.changeVolume(0.05) })
        compose.await("Volume of Living room TV: 60 %")
        assertEquals("""{"volume":0.6}""", core.last("playback.setVolume")!!.replace(Regex("0\\.6\\d*|0\\.5999\\d*"), "0.6"))
        core.showDevices(isTvActive = true, more = ""","unconfirmed":true""")
        compose.waitUntil { !app.grethe.playing.isElsewhere }
        assertFalse(compose.runOnUiThread { app.grethe.playing.changeVolume(0.05) })
    }

    @Test
    fun aSwipeUpwardsOpensThePageAndBackClosesIt() {
        core.showSong()
        open()
        compose.onNode(strip).performTouchInput { swipeUp(endY = top - 200) }
        compose.waitForIdle()
        assertTrue(isPageOpen())
        back()
        assertFalse(isPageOpen())
        compose.onNodeWithText("Recently played").assertExists()
    }

    /** A finger goes down by this [share] of the screen, and with [holds] it rests there before it lets go. */
    private fun drag(share: Float, millis: Long, holds: Boolean) {
        // The page moves along with the finger, and the window stays.
        compose.onRoot().performTouchInput {
            down(Offset(centerX, 200f))
            repeat(20) { moveBy(Offset(0f, share * height / 20), millis / 20) }
            if (holds) repeat(10) { moveBy(Offset.Zero, 50) }
            up()
        }
        compose.waitForIdle()
    }

    @Test
    fun draggingThePageDownClosesItAndOneThatStopsHalfwayReturns() {
        core.showSong()
        open()
        openPage()
        val top = { compose.onNodeWithText("From Glass Harbour").fetchSemanticsNode().boundsInWindow.top }
        val before = top()
        drag(0.4f, 600, holds = true)
        assertTrue(isPageOpen())
        assertEquals(before, top())
        drag(0.65f, 600, holds = true)
        assertFalse(isPageOpen())

        openPage()
        drag(0.3f, 150, holds = false)
        assertFalse(isPageOpen())
    }

    @Test
    fun theLyricsFollowTheSongAndATapJumpsToItsLine() {
        core.serveLyrics()
        core.showSong(position = 31.0)
        open()
        openPage()
        compose.press("Lyrics")
        compose.onNodeWithText("And walked the light to the wall").assertIsSelected()
        core.show("playback.position", """{"position":61}""")
        compose.waitUntil { compose.onAllNodes(hasText("If I break you with a pebble") and isSelected()).fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText("Keep the sky where I can reach").performClick()
        compose.waitUntil { core.last("playback.seek") != null }
        assertEquals("""{"position":51.0}""", core.last("playback.seek"))
    }

    @Test
    fun aSongWithoutLyricsSaysSo() {
        core.serveLyrics("""{"hasText":false,"lines":[]}""")
        core.showSong()
        open()
        openPage()
        compose.press("Lyrics")
        compose.await("No lyrics for this song.")
    }

    @Test
    fun theQueueJumpsLosesASongAndChangesItsOrder() {
        core.showSong()
        open()
        openPage()
        compose.press("Queue")
        compose.press("Salt on the Windowpane")
        compose.waitUntil { core.last("queue.playAt") == """{"index":2}""" }
        compose.press("Edit")
        compose.onNodeWithContentDescription("Remove Boats We Didn’t Take").performClick()
        compose.waitUntil { core.last("queue.remove") == """{"index":1}""" }
        compose.onNodeWithContentDescription("Move Glass Harbour").performCustomAccessibilityActionWithLabel("Move down")
        compose.waitUntil { core.last("queue.move") == """{"from":0,"to":1}""" }
        // The song that plays stays the one that plays.
        assertEquals(1, app.grethe.playing.queue.index)
        assertEquals("harbour-2", app.grethe.playing.queue.tracks[0].id)
        core.showQueue(index = 1, songs = listOf(1, 0, 2))
        compose.press("Done")
        compose.onNodeWithContentDescription("Move Glass Harbour").assertDoesNotExist()
    }

    /** Another device shows a queue of its own while a person holds the last song of this one, and then they go on. */
    private fun dragWhile(change: () -> Unit) {
        core.showSong()
        open()
        openPage()
        compose.press("Queue")
        compose.press("Edit")
        compose.startDragging("Salt on the Windowpane", rows = -1f)
        change()
        compose.waitForIdle()
        compose.endDragging(rows = -1f)
    }

    @Test
    fun aQueueThatBecomesShorterUnderAFingerStaysAsItCame() {
        dragWhile { core.showQueue(songs = listOf(1)) }
        assertEquals(listOf("harbour-2"), app.grethe.playing.queue.tracks.map { it.id })
        assertEquals(null, core.last("queue.move"))
    }

    @Test
    fun aQueueThatChangesUnderAFingerStaysAsItCame() {
        dragWhile { core.showQueue(songs = listOf(2, 1, 0)) }
        assertEquals(listOf("harbour-3", "harbour-2", "harbour-1"), app.grethe.playing.queue.tracks.map { it.id })
        assertEquals(null, core.last("queue.move"))
        // The next drag moves a song again.
        compose.onNodeWithContentDescription("Move Glass Harbour").performCustomAccessibilityActionWithLabel("Move up")
        compose.waitUntil { core.last("queue.move") == """{"from":2,"to":1}""" }
    }

    @Test
    fun aSongIsDraggedOnWhenTheNextOneBegins() {
        dragWhile { core.showQueue(index = 1) }
        assertEquals("""{"from":2,"to":0}""", core.last("queue.move"))
    }

    @Test
    fun aPageThatWasOpenWhenAndroidEndedTheAppWaitsForWhatPlaysAndIsForgottenWithoutIt() {
        core.showSong()
        var shown = app
        val android = StateRestorationTester(compose)
        android.setContent { shown.Content() }
        compose.await("Recently played")
        openPage()

        shown = TestApp().also(SampleLibrary::into)
        shown.core.showSong(isPlaying = false)
        android.emulateSavedInstanceStateRestore()
        compose.waitUntil { isPageOpen() }

        // The connection has brought nothing from before either.
        shown = TestApp().also(SampleLibrary::into)
        shown.core.show("playback", """{"kind":""}""")
        shown.core.showDevices()
        android.emulateSavedInstanceStateRestore()
        compose.await("Recently played")
        shown.core.show("playback", """{"kind":"","message":"Radio Kysten cannot be reached."}""")
        compose.await("Radio Kysten cannot be reached.")
        shown.core.showSong()
        compose.waitUntil { compose.onAllNodes(strip).fetchSemanticsNodes().isNotEmpty() }
        assertFalse(isPageOpen())
    }

    @Test
    fun whatWasSaidBeforeTheAppWasOpenedIsNotSaidAgain() {
        val refused = { count: Int -> core.showDevices(more = ""","failures":$count,"message":"The destination declined."""") }
        refused(2)
        core.showSong(more = ""","message":"Antenna Hill was skipped."""")
        open()
        compose.onNodeWithText("The destination declined.").assertDoesNotExist()
        compose.onNodeWithText("Antenna Hill was skipped.").assertDoesNotExist()
        refused(3)
        compose.await("The destination declined.")
        // What has happened while the app was hidden is news.
        compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)
        core.showSong(more = ""","message":"Breakwater was skipped."""")
        compose.activityRule.scenario.moveToState(Lifecycle.State.RESUMED)
        compose.await("Breakwater was skipped.")
    }

    @Test
    fun theAlbumOfASongInTheQueueIsNotOpenedTwice() {
        core.serve("library.album") { SampleLibrary.value("""{"publicId":"harbour","title":"Glass Harbour","artistName":"Ni Havne","detailText":"3 songs · 12 min"}""") }
        core.showSong()
        core.show("queue", """{"tracks":[{"publicId":"harbour-1","title":"Glass Harbour","albumId":"harbour"}],"index":0,"name":"Glass Harbour"}""")
        open()
        compose.pressTab("Albums")
        compose.press("Glass Harbour")
        compose.await("3 songs · 12 min")
        openPage()
        compose.press("Queue")
        compose.onNode(hasTextExactly("Glass Harbour") and hasClickAction()).performTouchInput { longClick() }
        compose.press("Go to album")
        compose.waitUntil { !isPageOpen() }
        back()
        compose.awaitGone("3 songs · 12 min")
    }

    @Test
    fun anOrderThatTheCoreRefusesIsTakenBack() {
        core.refuse("queue.move", "The queue cannot be changed now.")
        core.showSong()
        open()
        openPage()
        compose.press("Queue")
        compose.press("Edit")
        compose.onNodeWithContentDescription("Move Glass Harbour").performCustomAccessibilityActionWithLabel("Move down")
        compose.await("The queue cannot be changed now.")
        assertEquals("harbour-1", app.grethe.playing.queue.tracks[0].id)
    }

    @Test
    fun aStationIsLiveAndHasNeitherNextNorAQueue() {
        core.showStation()
        open()
        compose.onNodeWithContentDescription("Next").assertDoesNotExist()
        openPage()
        compose.onNodeWithText("Live").assertExists()
        compose.onNodeWithContentDescription("Position").assertDoesNotExist()
        compose.press("Queue")
        compose.await("A station has no queue.")
        compose.press("Lyrics")
        compose.await("No lyrics for this station.")
        back()
        compose.press("Radio")
        assertTrue(app.grethe.playing.isStation("kysten"))
    }

    @Test
    fun whatKeepsMusicFromPlayingStandsInPlaceOfTheArtist() {
        core.showSong(more = ""","reconnecting":true,"waiting":true""")
        open()
        compose.onNode(strip).assertTextContains("Waiting for the network…")
        core.showSong(more = ""","waiting":true""")
        compose.waitUntil { compose.onAllNodesWithText("Loading…").fetchSemanticsNodes().isNotEmpty() }
        core.showSong(isPlaying = false, more = ""","message":"The song could not be played."""")
        compose.await("The song could not be played.")
        compose.mainClock.advanceTimeBy(10_000)
        compose.awaitGone("The song could not be played.")
        // The notice has gone, and the page keeps the reason.
        openPage()
        compose.onNodeWithText("The song could not be played.").assertExists()
    }

    @Test
    fun thePageClosesWithTheLastSongAndStaysAwayWhenAnotherOneBegins() {
        core.showSong()
        open()
        openPage()
        core.show("playback", """{"kind":""}""")
        compose.waitUntil { !isPageOpen() }
        core.showSong(index = 1)
        compose.waitUntil { compose.onAllNodes(strip).fetchSemanticsNodes().isNotEmpty() }
        assertFalse(isPageOpen())
    }

    @Test
    fun thePageClosesWhenItsFilmComesToThisPhone() {
        core.showDevices(isTvActive = true)
        core.showFilm(isRemote = true)
        open()
        openPage()
        compose.onNodeWithText("Queue").assertDoesNotExist()
        core.showDevices()
        core.showFilm(isRemote = false)
        compose.waitUntil { !isPageOpen() }
    }
}
