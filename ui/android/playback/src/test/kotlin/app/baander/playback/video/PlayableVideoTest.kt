package app.baander.playback.video

import android.media.MediaCodecInfo.CodecProfileLevel
import androidx.media3.common.MimeTypes
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

class PlayableVideoTest {
    /** A decoder for pictures up to this size. */
    private fun decoder(type: String, width: Int, height: Int, vararg profiles: Int) =
        VideoDecoder(type, profiles.toList()) { wide, high -> wide <= width && high <= height }

    private val avc = decoder(MimeTypes.VIDEO_H264, 1920, 1088, CodecProfileLevel.AVCProfileHigh)
    private val hevc = decoder(MimeTypes.VIDEO_H265, 3840, 2160, CodecProfileLevel.HEVCProfileMain, CodecProfileLevel.HEVCProfileMain10)

    private fun playable(vararg decoders: VideoDecoder, received: List<String> = emptyList(), showsHdr: Boolean = true) =
        playableVideo(decoders.toList(), listOf("audio/mp4a-latm"), received, showsHdr)

    @Test
    fun `the largest decoder gives the size`() {
        val video = playable(avc, hevc)
        assertEquals(listOf("h264", "hevc"), video.videoCodecs)
        assertEquals(3840 to 2160, video.maxWidth to video.maxHeight)
        assertEquals(listOf("file", "hls"), video.transports)
    }

    @Test
    fun `HDR needs both a decoder with ten bits and a screen`() {
        assertTrue(playable(avc, hevc).supportsHdr)
        assertEquals(10, playable(avc, hevc).maxBitDepth)
        assertTrue("yuv420p10le" in playable(avc, hevc).pixelFormats)

        assertFalse(playable(avc, hevc, showsHdr = false).supportsHdr)
        assertEquals(10, playable(avc, hevc, showsHdr = false).maxBitDepth)

        val plain = playable(avc, decoder(MimeTypes.VIDEO_H265, 3840, 2160, CodecProfileLevel.HEVCProfileMain))
        assertFalse(plain.supportsHdr)
        assertEquals(8, plain.maxBitDepth)
        assertFalse("yuv420p10le" in plain.pixelFormats)
    }

    @Test
    fun `decoders for the films of old telephones do not count`() {
        val small = decoder(MimeTypes.VIDEO_MP4V, 352, 288, CodecProfileLevel.MPEG4ProfileAdvancedSimple)
        val simple = decoder(MimeTypes.VIDEO_MP4V, 1920, 1080, CodecProfileLevel.MPEG4ProfileSimple)
        val able = decoder(MimeTypes.VIDEO_MP4V, 1920, 1080, CodecProfileLevel.MPEG4ProfileAdvancedSimple)
        assertEquals(listOf("h264"), playable(avc, small, simple).videoCodecs)
        assertEquals(listOf("h264", "mpeg4"), playable(avc, small, able).videoCodecs)
    }

    @Test
    fun `a receiver takes sound that no decoder of the device does`() {
        val video = playable(avc, received = listOf("ac3", "truehd"))
        assertEquals(listOf("ac3", "truehd"), video.passthroughAudioCodecs)
        assertTrue(video.audioCodecs.containsAll(listOf("aac", "ac3", "truehd")))
        assertFalse("ac3" in playable(avc).audioCodecs)
        assertNull("Android mixes more channels down.", video.maxAudioChannels)
    }

    @Test
    fun `a device without decoders plays nothing`() {
        assertEquals(emptyList<String>(), playable().videoCodecs)
    }
}
