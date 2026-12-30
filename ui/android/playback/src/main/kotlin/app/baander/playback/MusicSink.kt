package app.baander.playback

import android.net.Uri
import androidx.media3.common.C
import androidx.media3.common.Format
import androidx.media3.common.MimeTypes
import androidx.media3.common.Timeline
import androidx.media3.common.util.Util
import androidx.media3.exoplayer.audio.AudioSink
import androidx.media3.exoplayer.audio.ForwardingAudioSink
import androidx.media3.extractor.DefaultExtractorsFactory
import androidx.media3.extractor.Extractor
import androidx.media3.extractor.ExtractorInput
import androidx.media3.extractor.ExtractorOutput
import androidx.media3.extractor.ForwardingExtractor
import androidx.media3.extractor.ForwardingExtractorInput
import androidx.media3.extractor.ForwardingExtractorOutput
import androidx.media3.extractor.ForwardingExtractorsFactory
import androidx.media3.extractor.ForwardingTrackOutput
import androidx.media3.extractor.PositionHolder
import androidx.media3.extractor.TrackOutput
import androidx.media3.extractor.mp4.Mp4Extractor
import androidx.media3.extractor.ogg.OggExtractor
import java.nio.ByteBuffer
import kotlin.text.Charsets.ISO_8859_1
import kotlin.math.roundToLong

/**
 * The way of music to the output. It goes there as samples also when the output could decode it, because the sound
 * stages cannot reach an encoded song.
 *
 * A Vorbis song stops at its own end. Its last packet holds more than that, which Media3 1.12 cuts off for Opus only.
 */
internal class MusicSink(sink: AudioSink) : ForwardingAudioSink(sink) {
    /** For the song that goes on. A jump begins anew. */
    private var current: AudioSink.AudioSinkConfig? = null
    private var songEndUs = C.TIME_UNSET
    private var streamOffsetUs = 0L
    private var sampleRate = 0
    private var frameSize = 0

    /** The sink has not taken all of it, so ExoPlayer hands it over again. */
    private var pending: ByteBuffer? = null

    override fun supportsFormat(format: Format) = isDecoded(format) && super.supportsFormat(format)

    override fun getFormatSupport(format: Format) =
        if (isDecoded(format)) super.getFormatSupport(format) else AudioSink.SINK_FORMAT_UNSUPPORTED

    private fun isDecoded(format: Format) = format.sampleMimeType == MimeTypes.AUDIO_RAW

    override fun setOutputStreamOffsetUs(outputStreamOffsetUs: Long) {
        streamOffsetUs = outputStreamOffsetUs
        super.setOutputStreamOffsetUs(outputStreamOffsetUs)
    }

    override fun configure(audioSinkConfig: AudioSink.AudioSinkConfig) {
        val format = audioSinkConfig.format
        // Android's AAC decoder sometimes names its format again behind the first samples. The sink would then cut the
        // encoder's delay from the song a second time.
        if (current?.mediaPeriodId == audioSinkConfig.mediaPeriodId && current?.format == format) return
        current = audioSinkConfig
        songEndUs = if (format.customData == EndsInsidePacket) durationOf(audioSinkConfig) else C.TIME_UNSET
        sampleRate = format.sampleRate
        frameSize = Util.getPcmFrameSize(format.pcmEncoding, format.channelCount)
        super.configure(audioSinkConfig)
    }

    /** What the file says. ExoPlayer estimates it for a file of unknown length, in which it cannot jump either. */
    private fun durationOf(config: AudioSink.AudioSinkConfig): Long {
        val period = config.timeline.getPeriodByUid(config.mediaPeriodId?.periodUid ?: return C.TIME_UNSET, Timeline.Period())
        val isStated = config.timeline.getWindow(period.windowIndex, Timeline.Window()).isSeekable
        return if (isStated) period.durationUs else C.TIME_UNSET
    }

    override fun handleBuffer(buffer: ByteBuffer, presentationTimeUs: Long, encodedAccessUnitCount: Int): Boolean {
        if (buffer !== pending && songEndUs != C.TIME_UNSET) cut(buffer, songEndUs - (presentationTimeUs - streamOffsetUs))
        val isTaken = super.handleBuffer(buffer, presentationTimeUs, encodedAccessUnitCount)
        pending = buffer.takeUnless { isTaken }
        return isTaken
    }

    private fun cut(buffer: ByteBuffer, leftUs: Long) {
        val left = (leftUs * sampleRate / C.MICROS_PER_SECOND.toDouble()).roundToLong().coerceAtLeast(0) * frameSize
        if (left < buffer.remaining()) buffer.limit(buffer.position() + left.toInt())
    }

    override fun flush() {
        current = null
        pending = null
        super.flush()
    }
}

/** Marks sound that ends with the duration of its file, in the middle of a packet. */
internal object EndsInsidePacket

internal class SongExtractors : ForwardingExtractorsFactory(DefaultExtractorsFactory().setConstantBitrateSeekingEnabled(true)) {
    override fun createExtractors() = marking(super.createExtractors())

    override fun createExtractors(uri: Uri, responseHeaders: Map<String, List<String>>) = marking(super.createExtractors(uri, responseHeaders))

    private fun marking(extractors: Array<Extractor>) = extractors.map {
        when (it) {
            is OggExtractor -> MarksVorbis(it)
            is Mp4Extractor -> LeavesChapters(it)
            else -> it
        }
    }.toTypedArray()

    /**
     * Media3 1.12 reads the title of every chapter in an MP4 file before the first sample, each with a request of its own
     * because they lie between the sound. The chapters of a book come from the core, so the file keeps its reference to them.
     */
    private class LeavesChapters(mp4: Mp4Extractor) : ForwardingExtractor(mp4) {
        override fun read(input: ExtractorInput, seekPosition: PositionHolder) = super.read(
            object : ForwardingExtractorInput(input) {
                override fun readFully(target: ByteArray, offset: Int, length: Int, allowEndOfInput: Boolean): Boolean {
                    val isRead = super.readFully(target, offset, length, allowEndOfInput)
                    // The header of a box is its size and its type.
                    if (isRead && length == 8 && String(target, offset + 4, 4, ISO_8859_1) == "chap") "free".toByteArray(ISO_8859_1).copyInto(target, offset + 4)
                    return isRead
                }
            },
            seekPosition,
        )
    }

    private class MarksVorbis(ogg: OggExtractor) : ForwardingExtractor(ogg) {
        override fun init(output: ExtractorOutput) = super.init(object : ForwardingExtractorOutput(output) {
            override fun track(id: Int, type: Int): TrackOutput = object : ForwardingTrackOutput(super.track(id, type)) {
                override fun format(format: Format) = super.format(
                    if (format.sampleMimeType == MimeTypes.AUDIO_VORBIS) format.buildUpon().setCustomData(EndsInsidePacket).build() else format,
                )
            }
        })
    }
}
