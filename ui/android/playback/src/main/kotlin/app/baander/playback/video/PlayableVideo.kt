package app.baander.playback.video

import android.content.Context
import android.hardware.display.DisplayManager
import android.media.MediaCodecInfo.CodecProfileLevel
import android.os.Build
import android.view.Display
import android.view.Display.HdrCapabilities
import androidx.media3.common.C
import androidx.media3.common.MimeTypes
import androidx.media3.exoplayer.audio.AudioCapabilities
import androidx.media3.exoplayer.mediacodec.MediaCodecUtil
import app.baander.client.PlayableMedia
import app.baander.playback.decodedTypes
import app.baander.playback.playableMusic

/**
 * What [app.baander.playback.Media3Player] plays of films with the decoders, the sound output and the screen that the
 * device has now. Another receiver or another screen can change it.
 *
 * The server compares one size and one depth of color for all codecs, so this names the most that any decoder takes.
 * [FilmPlayer] refuses a file that is too much for its own decoder, and the core then has the server encode it.
 */
fun playableVideo(context: Context): PlayableMedia {
    val decoders = VIDEO_CODECS.keys.flatMap { type ->
        MediaCodecUtil.getDecoderInfos(type, /* secure = */ false, /* tunneling = */ false).map { decoder ->
            VideoDecoder(type, decoder.profileLevels.map { it.profile }) { width, height -> decoder.isVideoSizeAndRateSupported(width, height, FILM_RATE) }
        }
    }
    val output = AudioCapabilities.getCapabilities(context, FILM_SOUND, /* routedDevice = */ null, /* spatializerChannelMasks = */ emptyList())
    return playableVideo(decoders, decodedTypes(), RECEIVED.filterKeys(output::supportsEncoding).values.toList(), showsHdr(context))
}

internal class VideoDecoder(val type: String, val profiles: List<Int>, val takes: (width: Int, height: Int) -> Boolean)

/** [received] are the codecs of sound that the output decodes itself. */
internal fun playableVideo(decoders: List<VideoDecoder>, decodedTypes: List<String>, received: List<String>, showsHdr: Boolean): PlayableMedia {
    val largest = SIZES.firstOrNull { (width, height) -> decoders.any { it.takes(width, height) } }
    // A decoder for small pictures, as of old telephones, would stand for a codec that plays no film.
    val (width, height) = SIZES.last { it.first >= minOf(largest?.first ?: 0, FULL_HD) }
    val able = decoders.filter { it.takes(width, height) && (it.type != MimeTypes.VIDEO_MP4V || CodecProfileLevel.MPEG4ProfileAdvancedSimple in it.profiles) }
    val isDeep = able.any { decoder -> decoder.profiles.any { it in DEEP[decoder.type].orEmpty() } }
    return PlayableMedia(
        containers = listOf("mp4", "mov", "matroska", "webm"),
        audioCodecs = (playableMusic(decodedTypes).audioCodecs + received).distinct(),
        transports = listOf("file", "hls"),
        videoCodecs = able.mapNotNull { VIDEO_CODECS[it.type] }.distinct(),
        passthroughAudioCodecs = received,
        pixelFormats = listOfNotNull("yuv420p", "yuvj420p", "nv12", "yuv420p10le".takeIf { isDeep }),
        maxWidth = largest?.first,
        maxHeight = largest?.second,
        maxBitDepth = if (isDeep) 10 else 8,
        supportsHdr = isDeep && showsHdr,
    )
}

/** The server knows one kind of HDR, and a film in it can be HDR10 or HLG. */
internal fun showsHdr(context: Context): Boolean {
    val screen = context.getSystemService(DisplayManager::class.java).getDisplay(Display.DEFAULT_DISPLAY) ?: return false
    val types = if (Build.VERSION.SDK_INT >= 34) screen.mode.supportedHdrTypes else @Suppress("DEPRECATION") screen.hdrCapabilities?.supportedHdrTypes
    return types != null && HdrCapabilities.HDR_TYPE_HDR10 in types && HdrCapabilities.HDR_TYPE_HLG in types
}

private const val FILM_RATE = 24.0
private const val FULL_HD = 1920

/** From the largest to the smallest. */
private val SIZES = listOf(7680 to 4320, 4096 to 2160, 3840 to 2160, 2560 to 1440, FULL_HD to 1080, 1280 to 720, 0 to 0)

/** Android's names of what Media3's extractors find in a file, with FFmpeg's. */
internal val VIDEO_CODECS = mapOf(
    MimeTypes.VIDEO_H264 to "h264",
    MimeTypes.VIDEO_H265 to "hevc",
    MimeTypes.VIDEO_AV1 to "av1",
    MimeTypes.VIDEO_VP9 to "vp9",
    MimeTypes.VIDEO_VP8 to "vp8",
    MimeTypes.VIDEO_MPEG2 to "mpeg2video",
    MimeTypes.VIDEO_MP4V to "mpeg4",
    MimeTypes.VIDEO_VC1 to "vc1",
)

/** The profiles with ten bits for a color. */
private val DEEP = mapOf(
    MimeTypes.VIDEO_H265 to setOf(CodecProfileLevel.HEVCProfileMain10, CodecProfileLevel.HEVCProfileMain10HDR10),
    MimeTypes.VIDEO_VP9 to setOf(CodecProfileLevel.VP9Profile2, CodecProfileLevel.VP9Profile2HDR),
    MimeTypes.VIDEO_AV1 to setOf(CodecProfileLevel.AV1ProfileMain10, CodecProfileLevel.AV1ProfileMain10HDR10),
)

private val RECEIVED = mapOf(
    C.ENCODING_AC3 to "ac3",
    C.ENCODING_E_AC3 to "eac3",
    C.ENCODING_DTS to "dts",
    C.ENCODING_DOLBY_TRUEHD to "truehd",
)
