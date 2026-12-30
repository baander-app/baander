package app.baander.playing

import androidx.activity.ComponentActivity
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.click
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTouchInput
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.playing.SamplePlaying.showBook
import app.baander.playing.SamplePlaying.showDevices
import app.baander.playing.SamplePlaying.showSong
import app.baander.playing.SamplePlaying.strip
import app.baander.press
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** A book or a podcast episode that plays, on a phone and on a tablet. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class SpokenFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also(SampleLibrary::into)
    private val core = app.core

    private fun open() {
        compose.setContent { app.Content() }
        compose.await("Recently played")
    }

    private fun has(button: String) = compose.onAllNodesWithContentDescription(button).fetchSemanticsNodes().isNotEmpty()
    private fun openPage() {
        compose.onNode(strip).performClick()
        compose.waitForIdle()
        assertTrue(has("Close"))
    }

    /** Presses the button and returns what the core was told, without the name of the operation. */
    private fun told(name: String, button: String): String {
        val before = core.calls.size
        compose.press(button)
        compose.waitUntil { core.calls.drop(before).any { it.startsWith("$name ") } }
        return checkNotNull(core.last(name))
    }

    @Test
    fun theStripNamesTheChapterAndSkipsForward() {
        core.showBook()
        open()
        compose.onNode(strip).assertTextContains("The Lamp on Hollow Point").assertTextContains("The Keeper Takes Over the Lamp")
        assertEquals("{}", told("spoken.skipForward", "Forward 30 seconds"))
        assertFalse(has("Next"))
    }

    @Test
    fun theButtonsOfABookSkipAndChangeTheChapter() {
        core.showBook()
        open()
        openPage()
        for (button in listOf("Shuffle", "Repeat", "Next", "Previous")) assertFalse(button, has(button))
        told("spoken.skipBack", "Back 15 seconds")
        // The covered strip has it too.
        compose.onAllNodesWithContentDescription("Forward 30 seconds").onLast().performClick()
        compose.waitUntil { core.last("spoken.skipForward") != null }
        told("playback.previous", "Previous chapter")
        told("playback.next", "Next chapter")
        core.showBook(position = 45_000.0)
        compose.await("The Long Night")
        compose.onNodeWithContentDescription("Next chapter").assertIsNotEnabled()
        compose.onNodeWithContentDescription("Previous chapter").assertIsEnabled()
    }

    @Test
    fun theSliderSpansTheChapterAndSeeksInTheWholeBook() {
        core.showBook()
        open()
        openPage()
        val slider = compose.onNodeWithContentDescription("Position in the chapter")
        slider.assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "15:55 of 19:47"))
        compose.onNodeWithContentDescription("Time in the whole book: 5:12:40 of 13:50:54").assertTextContains("5:12:40")
        slider.performTouchInput { click(centerLeft) }
        compose.waitUntil { core.last("playback.seek") != null }
        assertEquals("The chapter begins there.", """{"position":17805.0}""", core.last("playback.seek"))
    }

    @Test
    fun aFingerThatHoldsTheSliderWhileTheNextChapterBeginsChangesNothing() {
        core.showBook(position = 18_990.0)
        open()
        openPage()
        compose.onNodeWithContentDescription("Position in the chapter").performTouchInput {
            down(center)
            moveTo(center.copy(x = width * 0.7f))
        }
        core.showBook(position = 18_993.0)
        compose.await("Chapter 5")
        compose.onNodeWithContentDescription("Position in the chapter").performTouchInput { up() }
        compose.waitForIdle()
        assertEquals(null, core.last("playback.seek"))
    }

    @Test
    fun anEpisodeWithoutChaptersHasOneSliderAndNoList() {
        core.showBook(position = 1_840.0, hasChapters = false)
        open()
        openPage()
        compose.onNodeWithContentDescription("Position").assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "30:40 of 13:50:54"))
        compose.onNodeWithContentDescription("Time in the whole book", substring = true).assertDoesNotExist()
        assertFalse(has("Chapters"))
        compose.press("Sleep timer")
        compose.await("15 minutes")
        compose.onNodeWithText("End of chapter").assertDoesNotExist()
    }

    @Test
    fun theChaptersStandInThePlaceOfTheArtworkAndOnePlays() {
        core.showBook()
        open()
        openPage()
        compose.press("Chapters")
        compose.await("A Letter from the Mainland")
        compose.onNodeWithText("7:03:20").assertExists()
        assertEquals("""{"chapter":5}""", told("spoken.playChapter", "A Letter from the Mainland"))
        compose.press("Chapters")
        compose.awaitGone("A Letter from the Mainland")
    }

    @Test
    fun theSpeedGoesByOneStepByTheSliderAndByWhatIsChosenMost() {
        core.showBook()
        open()
        openPage()
        compose.press("Speed: 1.25×")
        assertEquals("""{"rate":1.3}""", told("spoken.setRate", "Faster"))
        assertEquals("""{"rate":1.2}""", told("spoken.setRate", "Slower"))
        assertEquals("""{"rate":1.75}""", told("spoken.setRate", "1.75×"))
        val slider = compose.onNodeWithContentDescription("Speed")
        slider.performTouchInput { click(centerLeft) }
        assertEquals("""{"rate":0.5}""", core.last("spoken.setRate"))
        slider.performTouchInput { click(centerRight) }
        assertEquals("""{"rate":3.0}""", core.last("spoken.setRate"))
        core.showBook(rate = 3.0)
        compose.waitUntil { app.grethe.playing.spoken.rate == 3.0 }
        compose.onNodeWithContentDescription("Faster").assertIsNotEnabled()
    }

    @Test
    fun everySpeedIsAStepOfItsOwn() {
        val spoken = Spoken(slowest = 0.5, fastest = 3.0)
        assertEquals(51, spoken.rateSteps)
        assertEquals((10..60).map { it / 20.0 }, (1..51).map(spoken::rateOf))
        assertEquals((1..51).toList(), (1..51).map { spoken.stepOf(spoken.rateOf(it)) })
        assertEquals(listOf("0.5×", "1×", "1.05×", "1.25×"), listOf(0.5, 1.0, 1.05, 1.25).map(::rateText))
    }

    @Test
    fun theSleepTimerIsChosenAndSaysWhatIsLeft() {
        core.showBook()
        open()
        openPage()
        compose.press("Sleep timer")
        compose.onNodeWithText("Off").assertIsSelected()
        assertEquals("""{"minutes":30}""", told("spoken.sleepAfter", "30 minutes"))
        core.showBook(sleep = """{"minutes":30,"minutesLeft":1}""")
        compose.press("Sleep timer: 1 minute left")
        compose.onNodeWithText("30 minutes").assertIsSelected()
        told("spoken.sleepAtChapterEnd", "End of chapter")
        core.showBook(sleep = """{"minutes":null,"minutesLeft":null}""")
        compose.press("Sleep timer: end of chapter")
        compose.onNodeWithText("End of chapter").assertIsSelected()
        told("spoken.stayAwake", "Off")
    }

    @Test
    fun backToMusicIsThereOnlyWithAQueueAndThePageGoesOnWithTheSong() {
        core.showBook(hasMusic = false)
        open()
        openPage()
        assertFalse(has("Back to music"))
        core.showBook()
        core.answer("spoken.returnToMusic") {
            core.showSong(index = 1, isPlaying = false)
            "null"
        }
        told("spoken.returnToMusic", "Back to music")
        compose.await("From Glass Harbour")
        assertTrue(has("Shuffle"))
    }

    @Test
    fun aFileThatTheServerPreparesSaysSo() {
        core.showBook(more = ""","preparing":true""")
        open()
        compose.onNode(strip).assertTextContains("Preparing…")
        core.showBook()
        compose.awaitGone("Preparing…")
    }

    @Test
    fun aBookOnAnotherDeviceThatHasNoNameYetHasASliderOverTheWhole() {
        core.showBook()
        core.show("playback", """{"kind":"spoken","title":"Spoken audio","remote":true,"playing":true,"duration":1200,"canSeek":true}""")
        core.show("playback.position", """{"position":0}""")
        open()
        openPage()
        compose.onNodeWithContentDescription("Position").assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "0:00 of 20:00"))
    }

    @Test
    fun aPageThatWasOpenWhenAndroidEndedTheAppWaitsForTheBookFromTheServer() {
        core.showBook()
        core.showDevices()
        var shown = app
        val android = StateRestorationTester(compose)
        android.setContent { shown.Content() }
        compose.await("Recently played")
        openPage()

        shown = TestApp().also(SampleLibrary::into)
        shown.core.show("playback", """{"kind":""}""")
        shown.core.show("playback.devices", """{"connected":false}""")
        shown.core.showBook(isPlaying = false)
        shown.core.show("playback", """{"kind":""}""")
        android.emulateSavedInstanceStateRestore()
        compose.await("Recently played")
        shown.core.showBook(isPlaying = false)
        shown.core.showDevices()
        compose.waitUntil { has("Close") }
        compose.onNodeWithText("Ellen Winther").assertExists()
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun aTabletHasTheChaptersInItsPanelAndTheTimeInTheWholeBookBesideTheSlider() {
        core.showBook()
        open()
        compose.await("A Letter from the Mainland")
        compose.onNodeWithText("5:12:40 / 13:50:54").assertExists()
        for (word in listOf("Queue", "Lyrics")) compose.onNodeWithText(word).assertDoesNotExist()
        assertEquals("""{"chapter":5}""", told("spoken.playChapter", "A Letter from the Mainland"))
        compose.press("Chapters")
        compose.awaitGone("A Letter from the Mainland")
        told("spoken.returnToMusic", "Back to music")
        core.showSong()
        compose.await("Glass Harbour")
        compose.press("Queue")
        compose.await("From Glass Harbour")
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun aTabletHasNoPanelForAnEpisodeWithoutChapters() {
        core.showBook(hasChapters = false)
        open()
        compose.await("The Lamp on Hollow Point")
        assertFalse(has("Chapters"))
        core.showBook()
        compose.await("A Letter from the Mainland")
    }
}
