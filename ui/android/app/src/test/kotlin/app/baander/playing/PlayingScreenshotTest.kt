package app.baander.playing

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.performClick
import app.baander.FakeCore
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitPictures
import app.baander.checkAccessibility
import app.baander.playing.SamplePlaying.NO_ROOM
import app.baander.playing.SamplePlaying.serveLyrics
import app.baander.playing.SamplePlaying.showBook
import app.baander.playing.SamplePlaying.showDevices
import app.baander.playing.SamplePlaying.showFilm
import app.baander.playing.SamplePlaying.showGetting
import app.baander.playing.SamplePlaying.showSong
import app.baander.playing.SamplePlaying.showStation
import app.baander.press
import com.github.takahirom.roborazzi.ExperimentalRoborazziApi
import com.github.takahirom.roborazzi.captureScreenRoboImage
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

/** Compares the strip, the page of what plays and the list of devices with their pictures in `src/test/screenshots`. */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class PlayingScreenshotTest(private val sample: Sample, private val isDark: Boolean, private val textSize: Int) {
    /** What the core says, what tells that the page is there, how it comes about, and what the core says then. */
    enum class Sample(val prepare: FakeCore.() -> Unit, val shown: String, val way: ComposeTestRule.() -> Unit = {}, val then: FakeCore.() -> Unit = {}) {
        Strip({ showSong() }, "Glass Harbour"),
        StripElsewhere({ showFilm(isRemote = true); showDevices(isTvActive = true) }, "On Living room TV"),
        StripRefused({
            showSong(isRemote = true, isPlaying = false)
            showDevices(isTvActive = true)
        }, "Previous playback is unconfirmed.", then = {
            showDevices(isTvActive = true, more = ""","unconfirmed":true,"overridable":true,"failures":1,"message":"${SamplePlaying.UNCONFIRMED}"""")
        }),
        Artwork({ showSong() }, "From Glass Harbour", { openPage() }),
        Queue({ showSong() }, "3:17", { openPage(); press("Queue") }),
        QueueEditing({ showSong(index = 1) }, "Done", { openPage(); press("Queue"); press("Edit") }),
        Lyrics({ showSong(); serveLyrics() }, "If I break you", { openPage(); press("Lyrics") }),
        Station({ showStation() }, "Live", { openPage() }),
        Elsewhere({ showSong(isRemote = true); showDevices(isTvActive = true) }, "Play here", { openPage() }),
        FilmElsewhere({ showFilm(isRemote = true); showDevices(isTvActive = true) }, "Play here", { openPage() }),
        StripBook({ showBook() }, "The Keeper Takes Over the Lamp"),
        Book({ showBook(sleep = """{"minutes":30,"minutesLeft":27}""") }, "Ellen Winther", { openPage() }),
        BookChapters({ showBook() }, "A Letter from the Mainland", { openPage(); press("Chapters") }),
        BookSpeed({ showBook() }, "1.75×", { openPage(); press("Speed: 1.25×") }),
        BookSleep({ showBook(sleep = """{"minutes":null,"minutesLeft":null}""") }, "End of chapter", { openPage(); press("Sleep timer: end of chapter") }),
        BookPreparing({ showBook(more = ""","preparing":true""", hasMusic = false) }, "Preparing…", { openPage() }),
        Episode({ showBook(position = 1_840.0, hasChapters = false, rate = 1.0) }, "Ellen Winther", { openPage() }),
        StripGetting({ showGetting() }, "Getting the episode…"),
        StripNotGot({ showGetting(failure = NO_ROOM) }, NO_ROOM),
        Getting({ showGetting() }, "Getting the episode…", { openPage() }),
        NotGot({ showGetting(failure = NO_ROOM) }, NO_ROOM, { openPage() }),
        BookElsewhere({ showBook(isRemote = true); showDevices(isTvActive = true) }, "Play here", { openPage() }),
        Devices({ showSong(); showDevices() }, "Study", { openPage(); press("Play on another device") }),
        DeviceLost({
            showSong(isRemote = true, isPlaying = false)
            showDevices(isTvActive = true, devices = """${SamplePlaying.PHONE},"active":false},${SamplePlaying.STUDY}""", more = ""","unconfirmed":true,"overridable":true""")
        }, "cannot be reached", { openPage(); press("Play on another device") }),
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun itLooksAsRecorded() {
        RuntimeEnvironment.setQualifiers("en-rUS-w412dp-h892dp-${if (isDark) "night" else "notnight"}-hdpi")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        val app = TestApp().apply {
            SampleLibrary.into(this)
            sample.prepare(core)
        }
        compose.setContent { app.Content() }
        compose.await("Recently played")
        sample.way(compose)
        sample.then(app.core)
        compose.await(sample.shown)
        compose.awaitPictures(app.grethe.covers)
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Playing$sample-Phone-${if (isDark) "Dark" else "Light"}-$textSize.png")
        compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    companion object {
        @JvmStatic
        @Parameters(name = "{0}, dark {1}, {2} percent")
        fun cases() = Sample.entries.flatMap { sample -> listOf(true, false).flatMap { isDark -> listOf(100, 200).map { arrayOf<Any>(sample, isDark, it) } } }
    }
}

private fun ComposeTestRule.openPage() {
    onNode(SamplePlaying.strip).performClick()
    waitForIdle()
}
