package app.baander

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import app.baander.viewing.SampleFilm
import com.github.takahirom.roborazzi.ExperimentalRoborazziApi
import com.github.takahirom.roborazzi.captureScreenRoboImage
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

/**
 * Compares the page of a film with its pictures in `src/test/screenshots`: on a phone in both directions and on a tablet.
 * The page is dark in every look, so only one picture is taken in the light one.
 */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class FilmScreenshotTest(private val page: Sample, private val screen: Screen, private val isDark: Boolean, private val textSize: Int) {
    enum class Screen(val size: String) { Phone("w412dp-h892dp-port"), Turned("w892dp-h412dp-land"), Tablet("w1280dp-h800dp-land"), UprightTablet("w800dp-h1280dp-port") }

    /** How a page comes about: what the core tells of the film, what is pressed, and what tells that it is there. */
    enum class Sample(val shown: String, val way: ComposeTestRule.() -> Unit, val film: SampleFilm.() -> Unit) {
        Episode("Season 1 · Episode 3", {}, { tell() }),
        Movie("1h 52m", {}, { movie() }),
        Tracks("Dansk · DAN", { press("Sound and subtitles") }, { tell() }),
        Quality("1080p", { press("Quality") }, { tell() }),
        UpNext("Starts in 8 s", {}, { tell("nextEpisode" to """{"title":"Slack Water","seconds":8}""") }),
        SkipIntro("Skip intro", {}, { tell("canSkipIntro" to true, "state" to "paused") }),
        Failed("Try again", {}, { tell("state" to "error", "error" to "This video could not be played. Try again.") }),
        Asks("Play it anyway?", {}, {
            tell("state" to "idle", "question" to "The server cannot send this video within your quality limit for metered connections. Play it anyway?")
        }),
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun thePageLooksAsRecorded() {
        RuntimeEnvironment.setQualifiers("en-rUS-${screen.size}-${if (isDark) "night" else "notnight"}-${if (screen.name.endsWith("Tablet")) "mdpi" else "hdpi"}")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        val app = TestApp().also(SampleLibrary::into)
        val film = SampleFilm(app.core)
        compose.setContent { app.Content() }
        compose.await("Recently played")
        page.film(film)
        compose.await(if (page == Sample.Movie) "1h 52m" else "Season 1 · Episode 3")
        page.way(compose)
        compose.await(page.shown)
        compose.awaitPictures(app.grethe.covers)
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Film$page-$screen-${if (isDark) "Dark" else "Light"}-$textSize.png")
        compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    companion object {
        @JvmStatic
        @Parameters(name = "{0}, {1}, dark {2}, {3} percent")
        fun cases(): List<Array<Any>> {
            val phone = Sample.entries.flatMap { page -> listOf(100, 200).map { arrayOf<Any>(page, Screen.Phone, true, it) } }
            val others = listOf(Sample.Episode, Sample.Tracks, Sample.UpNext).flatMap { page -> listOf(Screen.Turned, Screen.Tablet).map { arrayOf<Any>(page, it, true, 100) } }
            return phone + others + listOf(
                arrayOf(Sample.Episode, Screen.Phone, false, 100),
                arrayOf(Sample.Episode, Screen.Turned, true, 200),
                arrayOf(Sample.Episode, Screen.Tablet, true, 200),
                arrayOf(Sample.Episode, Screen.UprightTablet, true, 100),
            )
        }
    }
}
