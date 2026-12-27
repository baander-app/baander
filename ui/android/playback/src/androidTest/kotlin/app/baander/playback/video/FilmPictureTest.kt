package app.baander.playback.video

import android.app.UiAutomation
import android.content.pm.PackageManager
import android.graphics.Bitmap
import android.graphics.Color
import android.os.Bundle
import androidx.activity.ComponentActivity
import androidx.activity.compose.setContent
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.boundsInWindow
import androidx.compose.ui.layout.onGloballyPositioned
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.roundToIntRect
import androidx.test.core.app.ActivityScenario
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.client.PlayerItem.Source
import app.baander.client.SubtitleFile
import app.baander.client.TrackChoice
import app.baander.client.TrackKind
import app.baander.playback.FileServer
import app.baander.playback.PlayerRule
import app.baander.playback.Told
import app.baander.playback.song
import app.baander.playback.until
import kotlin.math.abs
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeFalse
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

class FilmActivity : ComponentActivity() {
    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        opened++
        setContent {
            FilmPicture(film, Modifier.fillMaxSize().onGloballyPositioned { space = it.boundsInWindow().roundToIntRect() }, covered)
        }
    }

    companion object {
        lateinit var film: Film

        @Volatile
        var space = IntRect.Zero

        @Volatile
        var opened = 0
        var covered by mutableStateOf(0.dp)
    }
}

/** The film on the screen of the device. */
@RunWith(AndroidJUnit4::class)
class FilmPictureTest {
    @get:Rule
    internal val player = PlayerRule()

    @get:Rule
    internal val files = FileServer()
    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val automation = instrumentation.uiAutomation
    private var activity: ActivityScenario<FilmActivity>? = null

    /** A slow emulator lays "System UI isn't responding" over the film. */
    @Before
    fun hideDialogs() = automation.executeShellCommand("settings put global hide_error_dialogs 1").close()

    @After
    fun close() {
        FilmActivity.covered = 0.dp
        automation.setRotation(UiAutomation.ROTATION_UNFREEZE)
        activity?.close()
    }

    private fun open(paused: Boolean = false, start: Double = 0.0): Told {
        FilmActivity.film = player.order { film }
        activity = ActivityScenario.launch(FilmActivity::class.java)
        return player.openFilm(song(1, Source.Address(files.address("film.mkv")), start, isVideo = true), paused)
    }

    private fun screenshot(): Bitmap = automation.takeScreenshot().copy(Bitmap.Config.ARGB_8888, false)

    /** Where the 16 by 9 picture is on the screen. */
    private fun picture(): IntRect =
        pictureIn(IntSize(FilmActivity.space.width, FilmActivity.space.height), 16 / 9f).translate(FilmActivity.space.topLeft)

    /** The color at a part of the picture's width and height. */
    private fun Bitmap.at(across: Double, down: Double): Int =
        picture().run { getPixel((left + across * width).toInt(), (top + down * height).toInt()) }

    private fun isLike(color: Int, red: Int, green: Int, blue: Int) =
        listOf(Color.red(color) - red, Color.green(color) - green, Color.blue(color) - blue).all { abs(it) < 60 }

    /** The bar of the subtitle covers this part of the film's green stripe. */
    private fun Bitmap.hasBar() = isLike(at(0.5, 0.86), 255, 235, 0) && !isLike(at(0.3, 0.86), 255, 235, 0) && !isLike(at(0.5, 0.8), 255, 235, 0)

    @Test
    fun theFilmFillsTheScreenWithItsShapeAndASubtitleOfPicturesIsAtItsPlace() {
        val told = open()
        until("the tracks") { told.tracks.isNotEmpty() }
        assertTrue(player.order { selectTrack(1, TrackChoice(TrackKind.SUBTITLE, 4, place = 0, count = 2, "hdmv_pgs_subtitle", "en", 0)) })
        until("the subtitle") { FilmActivity.film.cues.value.isNotEmpty() }
        player.order { setPaused(1, true) }
        until("it on the screen") { screenshot().hasBar() }
        val shot = screenshot()
        assertTrue("The picture has colors.", listOf(0.1, 0.4, 0.7).map { shot.at(it, 0.3) }.distinct().size > 1)
        val space = FilmActivity.space
        if (space.height > space.width) {
            assertEquals(Color.BLACK, shot.getPixel(space.center.x, picture().top / 2 + space.top / 2))
        }
    }

    @Test
    fun turningTheDeviceNeitherStopsNorFailsTheFilm() {
        assumeFalse("Nobody turns a TV.", instrumentation.targetContext.packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK))
        val told = open()
        until("the picture") { told.hasStarted && FilmActivity.film.isDrawn.value }
        val before = FilmActivity.opened
        automation.setRotation(UiAutomation.ROTATION_FREEZE_90)
        until("the turned page") { FilmActivity.opened > before && FilmActivity.space.width > FilmActivity.space.height }
        val turnedAt = player.position(1)
        until("the picture there") { !isLike(screenshot().at(0.4, 0.3), 0, 0, 0) }
        automation.setRotation(UiAutomation.ROTATION_FREEZE_0)
        until("the page as before") { FilmActivity.space.width < FilmActivity.space.height }
        until("the end") { told.end != null }
        assertEquals("ended FINISHED", told.end)
        assertTrue(turnedAt < 7)
        assertEquals("It played on.", listOf("contents", "started", "settled", "ended FINISHED"), told.all.distinct())
        assertNull(player.order { films.exo?.playerError })
    }

    @Test
    fun aTextStandsAtTheBottomOfThePicture() {
        val told = open(paused = true, start = 3.0)
        until("the start") { told.hasStarted }
        val text = "WEBVTT\n\n00:00.000 --> 00:08.000\nA line of the film\n"
        assertTrue(player.order { showSubtitleFile(1, SubtitleFile(text.encodeToByteArray(), SubtitleFile.Format.VTT, "", "en", emptyList())) })
        // The card lies around the text and lets nothing of the picture through.
        until("the card") { screenshot().hasCard(900..940) }

        // The page lays its controls over the lower third of the picture, and over what is below it.
        val below = FilmActivity.space.bottom - picture().bottom + picture().height / 3
        FilmActivity.covered = (below / instrumentation.targetContext.resources.displayMetrics.density).dp
        until("the card above them") { screenshot().run { !hasCard(900..940) && hasCard(500..640) } }
    }

    private fun Bitmap.hasCard(down: IntRange) = down.any { isLike(at(0.5, it / 1000.0), 10, 10, 11) }
}
