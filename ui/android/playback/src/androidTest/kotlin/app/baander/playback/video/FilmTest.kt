package app.baander.playback.video

import android.graphics.ImageFormat
import android.media.ImageReader
import android.os.Handler
import android.os.HandlerThread
import androidx.media3.common.Format
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.PlayerItem.Source
import app.baander.client.SubtitleFile
import app.baander.client.TrackChoice
import app.baander.client.TrackKind
import app.baander.playback.FileServer
import app.baander.playback.PlayerRule
import app.baander.playback.Told
import app.baander.playback.song
import app.baander.playback.until
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** The films that `scripts/make-test-films.sh` makes. They are 8 seconds long, and the title of a sound is its pitch. */
@RunWith(AndroidJUnit4::class)
class FilmTest {
    @get:Rule
    internal val player = PlayerRule()

    @get:Rule
    internal val files = FileServer()
    private val screen = HandlerThread("screen").apply { start() }
    private val pictures = ImageReader.newInstance(320, 180, ImageFormat.PRIVATE, 3)
    private val film get() = player.order { film }

    @Before
    fun show() {
        pictures.setOnImageAvailableListener({ it.acquireLatestImage()?.close() }, Handler(screen.looper))
        film.appears(pictures.surface)
    }

    @After
    fun hide() {
        film.disappears(pictures.surface)
        pictures.close()
        screen.quitSafely()
    }

    private fun open(name: String, start: Double = 0.0, paused: Boolean = false): Told =
        player.openFilm(song(1, Source.Address(files.address(name)), start, isVideo = true), paused)

    private fun sound(place: Int, count: Int, language: String = "eng") =
        TrackChoice(TrackKind.AUDIO, stream = place + 1, place, count, "aac", language, channels = 2)

    /** As the core does once it has heard of the tracks. */
    private fun choose(told: Told, choice: TrackChoice): Boolean {
        until("the tracks") { told.tracks.isNotEmpty() }
        return player.order { selectTrack(1, choice) }
    }

    private fun playsSound(what: String, matches: (Format) -> Boolean) =
        until(what) { player.order { films.exo?.audioFormat?.let(matches) ?: false } }

    @Test
    fun aFilmPlaysToItsEndAndCanBeWatchedAgain() {
        val told = open("film.mkv", start = 5.0)
        until("the end") { told.end != null }
        assertEquals("ended FINISHED", told.end)
        assertEquals(listOf("contents", "started", "settled"), told.all.distinct().take(3))
        assertEquals(5.0, told.positions.first(), 0.3)
        assertEquals(8.0, told.duration ?: 0.0, 0.1)
        assertEquals(24_000 / 1001.0, told.frameRate ?: 0.0, 0.01)
        until("a picture") { film.isDrawn.value }
        assertEquals(16 / 9f, film.shape.value ?: 0f, 0.01f)

        // The core pauses a film that has ended, and the viewer goes back into it.
        player.order { setPaused(1, true) }
        player.order { seek(1, 2.0) }
        until("the place") { told.all.count { it == "settled" } == 2 }
        assertEquals(2.0, player.position(1), 0.1)
        player.order { setPaused(1, false) }
        until("the second end", seconds = 20) { told.all.count { it == "ended FINISHED" } == 2 }
    }

    @Test
    fun theSecondSoundOfAMatroskaFileIsTheOneThatWasChosen() {
        val told = open("film.mkv")
        assertTrue(choose(told, sound(2, 3)))
        playsSound("the sound") { it.label == "1500" }
        assertEquals(listOf("1000", "1500"), told.tracks.filter { it.kind == TrackKind.AUDIO }.map { it.title })
        assertTrue(told.tracks.all { it.stream == null })
        until("the news of it") { told.tracks.single { it.plays && it.kind == TrackKind.AUDIO }.title == "1500" }

        // The first of the two differs from it in its title alone, which the server does not name.
        assertFalse(player.order { selectTrack(1, sound(1, 3)) })
        playsSound("the same sound") { it.label == "1500" }
    }

    @Test
    fun theSecondSoundOfAnMp4FileIsTheOneThatWasChosen() {
        val told = open("film.mp4")
        assertTrue(choose(told, sound(2, 3)))
        playsSound("the sound") { it.language == "en" }
        assertTrue(player.order { selectTrack(1, sound(1, 3, "dan")) })
        playsSound("the other sound") { it.language == "da" }
        assertFalse("It cannot be read.", player.order { selectTrack(1, sound(0, 3)) })
    }

    @Test
    fun withoutAChoiceTheFirstSoundPlaysWhateverTheDeviceSpeaks() {
        open("film.mp4")
        playsSound("the first sound") { it.language == "da" }
    }

    @Test
    fun aSubtitleOfPicturesComesFromTheFile() {
        val told = open("film.mkv")
        fun subtitle(stream: Int?, place: Int = 0) = TrackChoice(TrackKind.SUBTITLE, stream, place, count = 2, "hdmv_pgs_subtitle", "en", channels = 0)
        until("the film") { told.positions.any { it > 1.3 } }
        assertEquals("Nobody chose one.", emptyList<Any>(), film.cues.value)
        assertTrue(choose(told, subtitle(4)))
        until("the picture") { film.cues.value.isNotEmpty() }
        val cue = film.cues.value.single()
        assertEquals(480 to 60, cue.bitmap?.run { width to height })
        assertEquals(720 / 1920f, cue.position, 0.001f)
        assertEquals(900 / 1080f, cue.line, 0.001f)

        assertTrue(player.order { selectTrack(1, subtitle(null)) })
        until("its end") { film.cues.value.isEmpty() }
        assertTrue(player.order { selectTrack(1, subtitle(4)) })
        until("the picture again") { film.cues.value.isNotEmpty() }
        until("its own end") { film.cues.value.isEmpty() }
        assertEquals(5.0, player.position(1), 0.5)
    }

    private val texts = "WEBVTT\n\n00:00:01.000 --> 00:00:02.000\nOne\n\n10:00:02.500 --> 10:00:04.000 line:0\nTwo\nlines\n"

    private fun file(text: String) = SubtitleFile(text.encodeToByteArray(), SubtitleFile.Format.VTT, "", "en", emptyList())

    private fun shown() = film.cues.value.map { it.text.toString() }

    @Test
    fun aSubtitleFileRunsWithTheFilm() {
        val told = open("film.mp4")
        until("the start") { told.hasStarted }
        assertTrue(player.order { showSubtitleFile(1, file(texts)) })
        until("the first text") { shown() == listOf("One") }
        assertEquals(1.0, player.position(1), 0.3)
        until("its end") { shown().isEmpty() }
        assertEquals(2.0, player.position(1), 0.3)

        // As in a stream of the server, whose clock begins ten hours into the film.
        player.order { setSubtitleDelay(1, -36_000.0) }
        until("the second text") { shown() == listOf("Two\nlines") }
        assertEquals(2.5, player.position(1), 0.3)
        player.order { setPaused(1, true) }
        player.order { seek(1, 6.0) }
        until("no text there") { shown().isEmpty() }
        player.order { seek(1, 3.0) }
        until("the text there") { shown() == listOf("Two\nlines") }
        player.order { hideSubtitleFile(1) }
        assertEquals(emptyList<String>(), shown())
        assertFalse(player.order { showSubtitleFile(1, file("no subtitles")) })
    }

    @Test
    fun aFilmThatNoDecoderTakesFailsBeforeItPlays() {
        val told = open("deep.mkv")
        until("the failure") { told.end != null }
        assertEquals(listOf("ended FAILED"), told.all)
    }

    @Test
    fun aFilmBeginsPausedAndShowsItsPicture() {
        val told = open("film.mp4", start = 3.0, paused = true)
        until("the picture") { "settled" in told.all && film.isDrawn.value }
        Thread.sleep(500)
        assertEquals(3.0, player.position(1), 0.01)
        player.order { close(1) }
        assertFalse(film.isDrawn.value)
        assertNull(player.order { films.exo })
    }
}
