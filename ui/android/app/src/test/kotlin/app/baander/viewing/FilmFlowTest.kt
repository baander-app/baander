package app.baander.viewing

import android.content.pm.ActivityInfo
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.requiredSize
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.platform.WindowInfo
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp
import androidx.lifecycle.Lifecycle
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.hold
import app.baander.keepsScreenOn
import app.baander.playing.SamplePlaying.showDevices
import app.baander.press
import app.baander.pressTab
import kotlin.time.Duration.Companion.seconds
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Films and episodes on a phone and a tablet: how their page comes and goes, and what is done on it. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class FilmFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also(SampleLibrary::into)
    private val core = app.core
    private val film = SampleFilm(core)

    private fun open() {
        compose.setContent { app.Content() }
        compose.await("Recently played")
    }

    private fun play(vararg changes: Pair<String, Any?>) {
        open()
        film.tell(*changes)
        compose.await(if (changes.any { it.second == "movie" }) "The Lamp Keeper" else "A Light on Skerry Nine")
    }

    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun count(name: String) = core.calls.count { it.startsWith("$name ") }
    private fun isThere(label: String) = compose.onAllNodesWithContentDescription(label).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun aFilmThatBeginsHereOpensItsPageAndOneOnAnotherDeviceDoesNot() {
        open()
        core.show("playback", """{"kind":"video","title":"The Lamp Keeper","remote":true,"playing":true}""")
        compose.waitForIdle()
        compose.onNodeWithText("Recently played").assertIsDisplayed()

        film.movie()
        compose.await("Fill the screen")
        compose.onNodeWithText("The Lamp Keeper").assertIsDisplayed()
        compose.onNodeWithText("2019 · 1h 52m · 7.8 rating").assertIsDisplayed()
        // The words along the lower edge belong to the library.
        assertEquals(0, compose.onAllNodes(hasText("Radio") and isSelectable()).fetchSemanticsNodes().size)

        // It goes on elsewhere, or music plays in its place.
        film.close()
        compose.await("Recently played")
        compose.awaitGone("Fill the screen")
    }

    @Test
    fun leavingThePagePausesTheFilmAndPlayingItAgainOpensThePage() {
        play()
        back()
        compose.await("Recently played")
        assertEquals(1, count("playback.pause"))
        film.tell("state" to "paused")
        compose.waitForIdle()
        compose.onNodeWithText("Recently played").assertIsDisplayed()
        film.tell("state" to "playing")
        compose.await("A Light on Skerry Nine")
        assertEquals(0, count("video.close"))
    }

    @Test
    fun aFilmThatIsOverOrHasFailedGoesWithItsPage() {
        play()
        film.tell("state" to "error", "error" to "The server cannot be reached.")
        compose.press("Try again")
        assertEquals(1, count("video.retry"))
        compose.onNodeWithText("The server cannot be reached.").assertIsDisplayed()
        back()
        assertEquals(1, count("video.close"))
        assertEquals(0, count("playback.pause"))
    }

    @Test
    fun theFiveButtonsMoveInTheFilmAndBetweenEpisodes() {
        play()
        compose.press("Back 10 seconds")
        assertEquals("""{"position":816.0}""", core.last("playback.seek"))
        compose.press("Forward 10 seconds")
        assertEquals("""{"position":826.0}""", core.last("playback.seek"))
        compose.press("Pause")
        assertEquals(1, count("playback.pause"))
        film.tell("state" to "paused")
        compose.press("Play")
        assertEquals(1, count("playback.play"))
        compose.press("Next episode")
        assertTrue(core.last("video.open").orEmpty(), """"titleId":"s1-e4","title":"Harbour Watch · S01 E04 · Slack Water","position":826.0""" in core.last("video.open").orEmpty())
        compose.press("Previous episode")
        assertTrue(""""titleId":"s1-e2"""" in core.last("video.open").orEmpty())
        compose.press("The Long Mole")
        assertTrue(""""titleId":"s1-e5"""" in core.last("video.open").orEmpty())
    }

    @Test
    fun theLastEpisodeOfASeasonIsFollowedByTheNextSeasonAndTheLastOfAllByNothing() {
        play()
        film.tell("titleId" to "s1-e5", "videoId" to "v5")
        compose.await("New Keeper")
        film.tell("titleId" to "s2-e1", "videoId" to "v1")
        compose.await("Season 2 · Episode 1")
        compose.awaitGone("Next episodes")
        compose.onNodeWithContentDescription("Next episode").assertIsNotEnabled()
        compose.waitUntil(10_000) { runCatching { compose.onNodeWithContentDescription("Previous episode").assertIsEnabled() }.isSuccess }
        compose.press("Previous episode")
        assertTrue(""""titleId":"s1-e5"""" in core.last("video.open").orEmpty())
    }

    @Test
    fun theCountdownToTheNextEpisodeCanBeStoppedOrLeadsToItsPage() {
        play()
        film.tell("nextEpisode" to """{"title":"Slack Water","seconds":9}""")
        compose.await("Up next: Slack Water")
        compose.onNodeWithText("Starts in 9 s").assertIsDisplayed()
        compose.press("Cancel")
        assertEquals(1, count("video.cancelCountdown"))

        film.tell("nextEpisode" to null, "titleId" to "s1-e4", "videoId" to "v4", "title" to "Harbour Watch · S01 E04 · Slack Water")
        compose.await("Season 1 · Episode 4")
        compose.awaitGone("Up next: Slack Water")
        compose.onNodeWithText("Slack Water").assertIsDisplayed()

        // The next episode would begin without anybody there.
        film.tell("nextEpisode" to """{"title":"The Long Mole","seconds":9}""")
        compose.await("Up next: The Long Mole")
        back()
        assertEquals(2, count("video.cancelCountdown"))
    }

    @Test
    fun noEpisodeBeginsByItselfWhileNobodySeesTheApp() {
        play("nextEpisode" to """{"title":"Slack Water","seconds":9}""", "state" to "playing")
        compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)
        // A film that plays is paused, and its countdown with it.
        assertEquals(0, count("video.cancelCountdown"))
        compose.activityRule.scenario.moveToState(Lifecycle.State.RESUMED)
        film.tell("state" to "ended")
        compose.waitUntil(5_000) { app.grethe.film.video?.state == "ended" }
        compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)
        assertEquals(1, count("video.cancelCountdown"))
    }

    @Test
    fun theIntroIsSkippedWhileThereIsOne() {
        play("canSkipIntro" to true)
        compose.press("Skip intro")
        assertEquals(1, count("video.skipIntro"))
        film.tell("canSkipIntro" to false)
        compose.awaitGone("Skip intro")
    }

    @Test
    fun soundSubtitlesAndQualityAreChosenBesideThePicture() {
        play()
        compose.onNodeWithText("Dansk · DAN · AC3 · 5.1 · Subtitles: English").assertIsDisplayed()
        compose.press("Sound and subtitles")
        compose.onNodeWithTag("film below 0.0.dp").assertIsDisplayed()
        compose.press("English · ENG · AAC · 2 ch")
        assertEquals("""{"key":"a2"}""", core.last("video.selectAudio"))
        compose.press("Off")
        assertEquals("""{"key":""}""", core.last("video.selectSubtitle"))
        film.tell("subtitleTrack" to "")
        compose.waitForIdle()
        compose.onNodeWithText("Off").assertIsSelected()
        back()
        compose.awaitGone("Off")
        compose.onNodeWithText("Dansk · DAN · AC3 · 5.1 · No subtitles").assertIsDisplayed()
        compose.press("Quality")
        compose.press("720p")
        assertEquals("""{"quality":"720p"}""", core.last("video.selectQuality"))
        assertEquals(0, count("playback.pause"))
    }

    @Test
    fun aFilmThatTheServerCannotMakeSmallerAsksFirst() {
        val question = "The server cannot send this video within your quality limit for metered connections. Play it anyway?"
        open()
        film.tell("state" to "idle", "waiting" to true, "question" to question)
        compose.await(question)
        compose.onNodeWithText("Play the original over mobile data?").assertIsDisplayed()
        compose.onNodeWithText("Play").performClick()
        assertEquals(1, count("video.playAnyway"))
        film.tell("state" to "playing", "waiting" to false, "question" to "")
        compose.awaitGone(question)

        film.tell("state" to "idle", "question" to question)
        compose.press("Not now")
        assertEquals(1, count("video.close"))
        film.close()
        compose.await("Recently played")
    }

    @Test
    fun aWaitThatLastsAndANoticeSaySoOnThePage() {
        play("waiting" to true)
        compose.await("Loading…")
        film.tell("reconnecting" to true)
        compose.await("Reconnecting…")
        film.tell("waiting" to false, "reconnecting" to false, "notice" to "The subtitles are being prepared. They appear when they are ready.")
        compose.await("The subtitles are being prepared.")
        compose.awaitGone("Reconnecting…")
        compose.mainClock.advanceTimeBy(9_000)
        compose.awaitGone("The subtitles are being prepared. They appear when they are ready.")
    }

    @Test
    fun theScreenStaysOnOnlyWhileTheFilmPlays() {
        open()
        val view = compose.activity.window.decorView
        fun staysOn(): Boolean = compose.runOnIdle { view.keepsScreenOn() }
        assertFalse(staysOn())
        film.tell()
        compose.await("A Light on Skerry Nine")
        assertTrue(staysOn())
        film.tell("state" to "paused")
        compose.waitUntil(5_000) { !staysOn() }
        film.tell("state" to "playing")
        compose.waitUntil(5_000) { staysOn() }
        back()
        assertFalse(staysOn())
    }

    private var window by mutableStateOf(DpSize(412.dp, 892.dp))

    /** As an upright phone at first. A test turns it by the [window]. */
    private fun playInWindow() {
        compose.setContent {
            val turned = object : WindowInfo by LocalWindowInfo.current {
                override val containerDpSize get() = window
            }
            CompositionLocalProvider(LocalWindowInfo provides turned) { Box(Modifier.requiredSize(window)) { app.Content() } }
        }
        compose.await("Recently played")
        film.tell()
        compose.await("Fill the screen")
        compose.await("Season 1 · Episode 3")
    }

    @Test
    @Config(qualifiers = "w892dp-h892dp-hdpi")
    fun aTurnedPhoneShowsThePictureAloneAndTurnedBackThePage() {
        playInWindow()

        window = DpSize(892.dp, 412.dp)
        compose.awaitGone("Fill the screen")
        assertTrue(isThere("Back to the page"))
        // The controls go by themselves, and a press on the picture brings them back.
        compose.mainClock.advanceTimeBy(5_000)
        compose.waitForIdle()
        assertFalse(isThere("Pause"))
        compose.onNodeWithTag("film below 0.0.dp", useUnmergedTree = true).performClick()
        compose.waitForIdle()
        assertTrue(isThere("Pause"))
        film.tell("state" to "paused")
        compose.waitForIdle()
        compose.mainClock.advanceTimeBy(10_000)
        compose.waitForIdle()
        assertTrue(isThere("Play"))

        window = DpSize(412.dp, 892.dp)
        compose.await("Fill the screen")
        assertEquals("Turning asks nothing of the player.", emptyList<String>(), core.calls.filter { it.startsWith("video.") || it.startsWith("playback.") })
    }

    @Test
    @Config(qualifiers = "w892dp-h892dp-hdpi")
    fun theListOfDevicesStaysOpenOverATurnedFilm() {
        core.showDevices()
        playInWindow()
        window = DpSize(892.dp, 412.dp)
        compose.awaitGone("Fill the screen")
        compose.press("Play on another device")
        compose.await("This phone")
        compose.mainClock.advanceTimeBy(10_000)
        compose.waitForIdle()
        compose.onNodeWithText("This phone").assertExists()
        window = DpSize(412.dp, 892.dp)
        compose.await("Fill the screen")
        compose.onNodeWithText("This phone").assertExists()
        window = DpSize(892.dp, 412.dp)
        compose.awaitGone("Fill the screen")

        compose.press("Study")
        compose.awaitGone("This phone")
        assertEquals("""{"device":"study"}""", core.last("playback.moveTo"))
        // The controls wait for the list only.
        compose.mainClock.advanceTimeBy(5_000)
        compose.waitForIdle()
        assertFalse(isThere("Pause"))
    }

    @Test
    @Config(qualifiers = "w892dp-h892dp-hdpi")
    fun aNoticeThatWasReadDoesNotComeBackWhenThePhoneIsTurned() {
        val notice = "The subtitles could not be loaded."
        playInWindow()
        film.tell("notice" to notice)
        compose.await(notice)
        compose.mainClock.advanceTimeBy(9_000)
        compose.awaitGone(notice)
        window = DpSize(892.dp, 412.dp)
        compose.awaitGone("Fill the screen")
        compose.waitForIdle()
        compose.onNodeWithText(notice).assertDoesNotExist()
        // The next choice of a track fails as the first one did.
        film.tell("notice" to "")
        compose.waitForIdle()
        film.tell("notice" to notice)
        compose.await(notice)
    }

    @Test
    @Config(qualifiers = "w892dp-h892dp-hdpi")
    fun aButtonTurnsThePictureForSomebodyWhoDoesNotTurnThePhoneAndBackUndoesIt() {
        playInWindow()
        compose.press("Fill the screen")
        assertEquals(ActivityInfo.SCREEN_ORIENTATION_SENSOR_LANDSCAPE, compose.activity.requestedOrientation)
        window = DpSize(892.dp, 412.dp)
        compose.awaitGone("Fill the screen")
        back()
        assertEquals(ActivityInfo.SCREEN_ORIENTATION_SENSOR_PORTRAIT, compose.activity.requestedOrientation)
        assertEquals(0, count("playback.pause"))
        window = DpSize(412.dp, 892.dp)
        compose.await("Fill the screen")
        back()
        compose.await("Recently played")
        assertEquals(1, count("playback.pause"))
        assertEquals(ActivityInfo.SCREEN_ORIENTATION_UNSPECIFIED, compose.activity.requestedOrientation)
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun onATabletThePageStandsBesideThePicture() {
        play()
        compose.onNodeWithText("The boat goes out on the last of the tide, and somebody has moved the light.").assertIsDisplayed()
        compose.await("Next episodes")
        assertTrue(isThere("Pause"))
        compose.press("Quality")
        compose.onNodeWithText("1080p").assertIsDisplayed()
        compose.press("Close")
        compose.awaitGone("1080p")
    }

    @Test
    fun aFilmThatWasOpenWhenAndroidEndedTheAppOffersToGoOn() {
        val restoration = StateRestorationTester(compose)
        var shown = app
        restoration.setContent { shown.Content() }
        compose.await("Recently played")
        film.tell("titleId" to "s1-e4", "videoId" to "v4")
        compose.await("Slack Water")

        // A new process: the core has nothing open.
        shown = TestApp().also(SampleLibrary::into)
        SampleFilm(shown.core)
        restoration.emulateSavedInstanceStateRestore()
        compose.await("Resume at 13:46")
        compose.onNodeWithText("Slack Water").assertIsDisplayed()
        compose.press("Resume")
        assertTrue(""""titleId":"s1-e4"""" in shown.core.last("video.open").orEmpty() && """"position":826.0""" in shown.core.last("video.open").orEmpty())
        compose.press("Start over")
        assertTrue(""""position":0.0""" in shown.core.last("video.open").orEmpty())
        assertNull(shown.core.last("playback.pause"))
        SampleFilm(shown.core).tell("titleId" to "s1-e4", "videoId" to "v4")
        compose.await("Fill the screen")
    }

    @Test
    fun aFilmThatHasLoadedFurtherIsTheSameFilmForItsPage() {
        play()
        val shown = app.grethe.film
        val before = shown.video
        film.tell("bufferedUntil" to 1101)
        compose.waitForIdle()
        assertEquals(before, shown.video)
        assertEquals(1101.seconds, shown.loaded)
        film.tell("canSkipIntro" to true)
        compose.await("Skip intro")
    }

    @Test
    fun aDiscThatTheServerCannotPlaySaysWhyInPlaceOfPlay() {
        core.serve("movies.movie") {
            SampleLibrary.value("""{"publicId":"lamp","title":"The Lamp Keeper","playsVideoId":"disc","videos":[
                {"publicId":"disc","sourceKind":"disc","unavailableText":"This disc needs a server that encodes video."}]}""")
        }
        open()
        compose.press("Movies")
        compose.pressTab("All movies")
        compose.press("The Lamp Keeper")
        compose.await("This disc needs a server that encodes video.")
        assertEquals(0, compose.onAllNodes(hasText("Play")).fetchSemanticsNodes().size)
    }

    @Test
    fun anEpisodeThatWasBegunCanStartOverFromItsMenu() {
        open()
        compose.press("TV")
        compose.pressTab("Shows")
        compose.press("Harbour Watch")
        compose.hold("Slack Water")
        compose.press("Start over")
        assertTrue(core.last("video.open").orEmpty(), """"position":0.0""" in core.last("video.open").orEmpty())
    }
}
