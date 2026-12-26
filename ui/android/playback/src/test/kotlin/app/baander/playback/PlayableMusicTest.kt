package app.baander.playback

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class PlayableMusicTest {
    @Test
    fun `a codec is offered when the device has a decoder for it`() {
        val music = playableMusic(listOf("audio/mpeg", "audio/FLAC", "audio/mp4a-latm", "audio/opus", "video/avc", "audio/amr-wb"))
        assertEquals(setOf("mp3", "flac", "aac", "opus"), music.audioCodecs.filterNot { it.startsWith("pcm") }.toSet())
        assertTrue("alac" in playableMusic(listOf("audio/alac")).audioCodecs)
    }

    @Test
    fun `samples need no decoder, but the compressed ones of telephony do`() {
        val without = playableMusic(emptyList()).audioCodecs
        assertTrue("pcm_s24le" in without)
        assertFalse("pcm_alaw" in without)
        assertTrue("pcm_alaw" in playableMusic(listOf("audio/g711-alaw")).audioCodecs)
    }

    @Test
    fun `files that Media3 cannot open come from the server in another form`() {
        val music = playableMusic(listOf("audio/x-ms-wma", "audio/mpeg"))
        assertFalse(music.containers.any { it == "asf" || it == "aiff" })
        assertFalse(music.audioCodecs.any { it.startsWith("wma") })
        assertTrue(music.passthroughAudioCodecs.isEmpty())
    }
}
