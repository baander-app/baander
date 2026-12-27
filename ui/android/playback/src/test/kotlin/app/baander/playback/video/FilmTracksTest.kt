package app.baander.playback.video

import androidx.media3.common.C
import androidx.media3.common.Format
import androidx.media3.common.MimeTypes
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.TrackChoice
import app.baander.client.TrackKind
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class FilmTracksTest {
    private fun sound(type: String, language: String?, channels: Int = 2, isDefault: Boolean = false) = Format.Builder().setSampleMimeType(type)
        .setLanguage(language).setChannelCount(channels).setSelectionFlags(if (isDefault) C.SELECTION_FLAG_DEFAULT else 0).build()

    private val aac = MimeTypes.AUDIO_AAC

    private fun choice(place: Int, count: Int, codec: String, language: String, channels: Int = 2) =
        TrackChoice(TrackKind.AUDIO, stream = place + 1, place, count, codec, language, channels)

    @Test
    fun `tracks that are all there have their place in the file`() {
        val twins = listOf(sound(aac, "eng"), sound(aac, "eng"), sound(MimeTypes.AUDIO_AC3, "dan", 6))
        assertEquals(0, placeOf(choice(0, 3, "aac", "eng"), twins))
        assertEquals(1, placeOf(choice(1, 3, "aac", "eng"), twins))
        // The header of a file can name other channels than the sound has.
        assertEquals(2, placeOf(choice(2, 3, "ac3", "dan", 8), twins))
        assertNull("The file is another one.", placeOf(choice(2, 3, "aac", "dan"), twins))
    }

    @Test
    fun `a missing track moves the ones behind it up`() {
        // The first of three cannot be read.
        val read = listOf(sound(aac, "eng"), sound(aac, "dan"))
        assertEquals(0, placeOf(choice(1, 3, "aac", "eng"), read))
        assertEquals(1, placeOf(choice(2, 3, "aac", "dan"), read))
        assertNull(placeOf(choice(0, 3, "tta", "eng"), read))
    }

    @Test
    fun `two tracks that could both be meant are none`() {
        val read = listOf(sound(aac, "eng"), sound(aac, "eng"))
        assertNull(placeOf(choice(1, 3, "aac", "eng"), read))
        // The last of three can only be the last one here.
        assertEquals(1, placeOf(choice(2, 3, "aac", "eng"), read))
        assertNull("The channels are others.", placeOf(choice(2, 3, "aac", "eng", 6), read))
    }

    @Test
    fun `languages are compared as the file and the server write them`() {
        val read = listOf(sound(aac, "ger"), sound(aac, "en-GB"), sound(aac, "und"))
        assertEquals(0, placeOf(choice(1, 5, "aac", "de"), read.take(2)))
        assertEquals(1, placeOf(choice(2, 5, "aac", "eng"), read.take(2)))
        // Without a language it could be the other as well.
        assertNull(placeOf(choice(3, 5, "aac", "eng"), read))
    }

    @Test
    fun `subtitles keep their codec although ExoPlayer has turned them into cues`() {
        fun cues(type: String) = Format.Builder().setSampleMimeType(MimeTypes.APPLICATION_MEDIA3_CUES).setCodecs(type).setLanguage("en").build()
        val read = listOf(cues(MimeTypes.APPLICATION_SUBRIP), cues(MimeTypes.APPLICATION_PGS))
        fun chosen(place: Int, codec: String) = TrackChoice(TrackKind.SUBTITLE, stream = 9, place, count = 3, codec, "en", channels = 0)
        assertEquals(1, placeOf(chosen(2, "hdmv_pgs_subtitle"), read))
        assertNull(placeOf(chosen(0, "hdmv_pgs_subtitle"), read))
    }

    @Test
    fun `a stream of which only the number is known is found when there is no other`() {
        val picture = Format.Builder().setSampleMimeType(MimeTypes.VIDEO_H264).build()
        val choice = TrackChoice(TrackKind.VIDEO, stream = 0, place = 0, count = 0, codec = "", language = "", channels = 0)
        assertEquals(0, placeOf(choice, listOf(picture)))
        assertNull(placeOf(choice, listOf(picture, picture)))
    }

    @Test
    fun `without a choice the sound is the one that the server takes`() {
        assertEquals(1, defaultPlace(listOf(sound(aac, "eng"), sound(aac, "dan", isDefault = true))))
        assertEquals(0, defaultPlace(listOf(sound(aac, "eng"), sound(aac, "dan"))))
    }
}
