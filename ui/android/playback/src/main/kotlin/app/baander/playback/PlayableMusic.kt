package app.baander.playback

import android.media.MediaCodecList
import app.baander.client.PlayableMedia

/** What [Media3Player] plays of music and radio with the decoders of this device. */
fun playableMusic(): PlayableMedia = playableMusic(decodedTypes())

internal fun decodedTypes(): List<String> =
    MediaCodecList(MediaCodecList.REGULAR_CODECS).codecInfos.filterNot { it.isEncoder }.flatMap { it.supportedTypes.asList() }

internal fun playableMusic(decodedTypes: List<String>): PlayableMedia {
    val decoded = decodedTypes.map(String::lowercase)
    return PlayableMedia(
        containers = listOf("mp3", "flac", "ogg", "wav", "aac", "mp4", "mov", "matroska", "webm"),
        audioCodecs = SAMPLES + CODECS.filterKeys(decoded::contains).values,
        transports = listOf("file", "hls"),
    )
}

/** Media3 reads them itself. */
private val SAMPLES = listOf("pcm_u8", "pcm_s16le", "pcm_s24le", "pcm_s32le", "pcm_f32le")

/** Android's names of what Media3's extractors find in a file, with FFmpeg's. */
internal val CODECS = mapOf(
    "audio/mpeg" to "mp3",
    "audio/mpeg-l2" to "mp2",
    "audio/mp4a-latm" to "aac",
    "audio/flac" to "flac",
    "audio/opus" to "opus",
    "audio/vorbis" to "vorbis",
    "audio/alac" to "alac",
    "audio/ac3" to "ac3",
    "audio/eac3" to "eac3",
    "audio/vnd.dts" to "dts",
    "audio/g711-alaw" to "pcm_alaw",
    "audio/g711-mlaw" to "pcm_mulaw",
)
