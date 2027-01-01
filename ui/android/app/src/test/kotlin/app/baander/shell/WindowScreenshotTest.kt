package app.baander.shell

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import app.baander.FakeCore
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitPictures
import app.baander.checkAccessibility
import app.baander.playing.SamplePlaying
import app.baander.playing.SamplePlaying.NO_ROOM
import app.baander.playing.SamplePlaying.serveLyrics
import app.baander.playing.SamplePlaying.showBook
import app.baander.playing.SamplePlaying.showDevices
import app.baander.playing.SamplePlaying.showFilm
import app.baander.playing.SamplePlaying.showGetting
import app.baander.playing.SamplePlaying.showSong
import app.baander.playing.SamplePlaying.showStation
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

/**
 * Compares the library with its pictures in `src/test/screenshots` while a song plays: on a tablet in both directions, on
 * an open foldable in both directions, and on a phone that is held sideways.
 */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class WindowScreenshotTest(private val sample: Sample, private val screen: Screen, private val isDark: Boolean, private val textSize: Int) {
    enum class Screen(val size: String) {
        TabletLying("w1280dp-h800dp-land"),
        TabletUpright("w800dp-h1280dp-port"),
        FoldableLying("w841dp-h701dp-land"),
        FoldableUpright("w701dp-h841dp-port"),
        PhoneSideways("w892dp-h412dp-land"),
    }

    /** How a page comes about, what tells that it is there, and what the core shows besides the sample library. */
    enum class Sample(val shown: String, val way: ComposeTestRule.() -> Unit, val prepare: FakeCore.() -> Unit = { showSong() }) {
        MusicHome("Recently played", {}),
        Albums("Ferry Hours", { pressTab("Albums") }),
        Album("16 min", { pressTab("Albums"); press("Brushes on Slate") }),
        Songs("After the Frost", { pressTab("Songs") }),
        Playlist("Antenna Hill", { pressTab("Playlists"); press("Sunday, slowly") }),
        PlaylistEditing("Done", { pressTab("Playlists"); press("Sunday, slowly"); press("Edit") }),
        NewPlaylist("Create", { pressTab("Playlists"); press("New playlist") }),
        AllMovies("Kite Season", { press("Movies"); pressTab("All movies") }),
        SearchFound("Harbour Watch", { press("Search"); onNodeWithContentDescription("Search your library").performTextInput("harb") }),
        Starred("AAC 192 kbps", { press("Radio") }, { showStation() }),
        Lyrics("If I break you", { pressTab("Albums"); onNodeWithContentDescription("Lyrics").performClick() }, { showSong(); serveLyrics() }),
        Queue("3:17", { pressTab("Albums"); onNodeWithContentDescription("Queue").performClick() }),
        Elsewhere("Play here", { press("Movies") }, { showSong(isRemote = true); showDevices(isTvActive = true) }),
        FilmElsewhere("Play here", { press("Movies") }, { showFilm(isRemote = true); showDevices(isTvActive = true) }),
        Devices("Study", { press("Play on another device") }, { showSong(); showDevices() }),
        Book("The Keeper Takes Over the Lamp · Ellen Winther", { press("Movies") }, { showBook(sleep = """{"minutes":30,"minutesLeft":27}""") }),
        BookChapters("A Letter from the Mainland", { press("Movies"); press("Chapters") }, { showBook() }),
        BookSpeed("1.75×", { press("Movies"); press("Speed: 1.25×") }, { showBook() }),
        Getting("Getting the episode…", { press("Movies") }, { showGetting() }),
        NotGot(NO_ROOM, { press("Movies") }, { showGetting(failure = NO_ROOM) }),
        Settings("Equalizer", { press("Account and settings") }),
        NowPlaying("From Glass Harbour", { onNode(SamplePlaying.strip).performClick() }),
        NowPlayingQueue("3:17", { onNode(SamplePlaying.strip).performClick(); press("Queue") }),
        NowPlayingBook("Ellen Winther", { onNode(SamplePlaying.strip).performClick() }, { showBook() }),
        NowPlayingGetting("Getting the episode…", { onNode(SamplePlaying.strip).performClick() }, { showGetting() }),
        NowPlayingElsewhere("Play here", { onNode(SamplePlaying.strip).performClick() }, { showSong(isRemote = true); showDevices(isTvActive = true) }),
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun itLooksAsRecorded() {
        RuntimeEnvironment.setQualifiers("en-rUS-${screen.size}-${if (isDark) "night" else "notnight"}-mdpi")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        val app = TestApp().apply {
            SampleLibrary.into(this)
            SampleLibrary.answerSearches(this)
            sample.prepare(core)
        }
        compose.setContent { app.Content() }
        compose.await("Recently played")
        sample.way(compose)
        compose.await(sample.shown)
        compose.awaitPictures(app.grethe.covers)
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Window$sample-$screen-${if (isDark) "Dark" else "Light"}-$textSize.png")
        compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    companion object {
        private val onTablet =
            Sample.entries - setOf(Sample.NowPlaying, Sample.NowPlayingQueue, Sample.NowPlayingBook, Sample.NowPlayingGetting, Sample.NowPlayingElsewhere)
        private val samples = mapOf(
            // The queue and the chapters stand beside a lying page from the start.
            Screen.TabletLying to onTablet - Sample.Queue - Sample.BookChapters,
            Screen.TabletUpright to onTablet,
            Screen.FoldableLying to listOf(Sample.MusicHome, Sample.Album, Sample.Queue, Sample.Book, Sample.NotGot),
            Screen.FoldableUpright to listOf(Sample.MusicHome, Sample.Album, Sample.NewPlaylist, Sample.NowPlaying),
            Screen.PhoneSideways to
                listOf(
                    Sample.MusicHome, Sample.Album, Sample.NewPlaylist, Sample.NowPlaying, Sample.NowPlayingQueue, Sample.NowPlayingBook, Sample.NowPlayingGetting,
                    Sample.NowPlayingElsewhere,
                ),
        )
        private val inLargeText = setOf(
            Sample.MusicHome, Sample.Album, Sample.Queue, Sample.Elsewhere, Sample.Book, Sample.Getting, Sample.NotGot, Sample.NowPlaying, Sample.NowPlayingBook,
            Sample.NowPlayingGetting, Sample.NowPlayingElsewhere,
        )

        @JvmStatic
        @Parameters(name = "{0}, {1}, dark {2}, {3} percent")
        fun cases() = samples.flatMap { (screen, pages) ->
            pages.flatMap { page -> listOf(true, false).map { arrayOf<Any>(page, screen, it, 100) } } +
                pages.filter { it in inLargeText }.map { arrayOf<Any>(it, screen, true, 200) }
        }
    }
}
