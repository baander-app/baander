package app.baander

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performTextInput
import app.baander.search.answerSearches
import com.github.takahirom.roborazzi.ExperimentalRoborazziApi
import com.github.takahirom.roborazzi.captureScreenRoboImage
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

/** Compares every page of the library with its picture in `src/test/screenshots`, on a phone in both looks. */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class LibraryScreenshotTest(private val page: Sample, private val isDark: Boolean, private val textSize: Int) {
    /** How a page comes about: what is pressed, what tells that it is there, and what the core shows besides the sample library. */
    enum class Sample(val shown: String, val way: ComposeTestRule.() -> Unit, val prepare: TestApp.() -> Unit = {}) {
        MusicHome("Recently played", {}),
        Albums("Ferry Hours", { pressTab("Albums") }),
        Artists("Buster Larsen", { pressTab("Artists") }),
        Songs("After the Frost", { pressTab("Songs") }, {
            core.show("playback", """{"kind":"song","id":"tide-1","title":"Antenna Hill","subtitle":"Nordgående Tog","artworkUrl":"/covers/tide","canSkip":true}""")
        }),
        Playlists("Sunday, slowly", { pressTab("Playlists") }),
        Genres("Folk", { pressTab("Genres") }),
        Favorites("Late Bloom", {
            pressTab("Favorites")
            // At a large size the tabs leave no room for more than the first shelf, which is called as one of them.
            waitUntil("the albums", 10_000) { onAllNodesWithText("Albums").fetchSemanticsNodes().size == 2 }
        }),
        Album("Tram No. 6", { pressTab("Albums"); press("Brushes on Slate") }),
        Artist("1 album", { pressTab("Artists"); press("Lily Broberg") }),
        Playlist("Antenna Hill", { pressTab("Playlists"); press("Sunday, slowly") }),
        PlaylistEditing("Done", { pressTab("Playlists"); press("Sunday, slowly"); press("Edit") }),
        SongMenu("Go to album", { pressTab("Songs"); hold("Antenna Hill") }),
        AddToPlaylist("Train home", { pressTab("Songs"); hold("Antenna Hill"); press("Add to playlist…") }),
        NewPlaylist("Create", { pressTab("Playlists"); press("New playlist") }),
        Told("Song removed.", { pressTab("Playlists"); press("Sunday, slowly"); hold("Antenna Hill"); press("Remove from this playlist") }),
        MoviesHome("Continue watching", { press("Movies") }),
        AllMovies("Kite Season", { press("Movies"); pressTab("All movies") }),
        MovieGenres("Comedy", { press("Movies"); pressTab("Genres") }),
        Movie("More like this", { press("Movies"); pressTab("All movies"); press("The Lamp Keeper") }),
        TvHome("Up next", { press("TV") }),
        Shows("Signal Hill", { press("TV"); pressTab("Shows") }),
        Series("Fog Signal", { press("TV"); pressTab("Shows"); press("Harbour Watch") }),
        Starred("Radio Kysten", { press("Radio") }),
        Stations("Harbour 88", { press("Radio"); pressTab("Stations") }),
        NoStations("Choose a country", { press("Radio"); pressTab("Stations") }, { core.serve("radio.countries") { SampleLibrary.countries() } }),
        Countries("Norway", { press("Radio"); pressTab("Stations"); press("Countries") }),
        SearchRecent("Recent", { press("Search") }),
        SearchFound("Harbour Watch", { press("Search"); onNodeWithContentDescription("Search your library").performTextInput("harb") }, {
            core.serve("search.movies") { """{"value":null,"failure":{"message":"Could not search movies. Try again.","code":"server_error"}}""" }
        }),
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun thePageLooksAsRecorded() {
        RuntimeEnvironment.setQualifiers("en-rUS-w412dp-h892dp-${if (isDark) "night" else "notnight"}-hdpi")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        val app = TestApp().apply {
            SampleLibrary.into(this)
            SampleLibrary.answerSearches(this)
            page.prepare(this)
        }
        compose.setContent { app.Content() }
        page.way(compose)
        compose.await(page.shown)
        compose.awaitPictures(app.grethe.covers)
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Library$page-Phone-${if (isDark) "Dark" else "Light"}-$textSize.png")
        compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    companion object {
        @JvmStatic
        @Parameters(name = "{0}, dark {1}, {2} percent")
        fun cases() = Sample.entries.flatMap { page -> listOf(true, false).flatMap { isDark -> listOf(100, 200).map { arrayOf<Any>(page, isDark, it) } } }
    }
}
