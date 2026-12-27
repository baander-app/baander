package app.baander.playback.sound

import android.media.MediaCodec
import android.media.MediaCodec.BUFFER_FLAG_END_OF_STREAM
import android.media.MediaFormat
import androidx.media3.common.C.ENCODING_PCM_16BIT
import androidx.media3.common.audio.AudioProcessor.AudioFormat
import androidx.media3.inspector.MediaExtractorCompat
import java.nio.ByteBuffer

/** The sound of a file, decoded as fast as the device can. */
internal class DecodedSong(private val file: MediaExtractorCompat) : AutoCloseable {
    private val codec: MediaCodec
    private val info = MediaCodec.BufferInfo()
    private var isRead = false
    private var isDecoded = false
    private var given: Int? = null

    /** Of the last samples that [next] gave. */
    var format: AudioFormat = AudioFormat.NOT_SET
        private set

    init {
        val track = (0 until file.trackCount).first { mimeOf(file.getTrackFormat(it)).startsWith("audio/") }
        file.selectTrack(track)
        val encoded = file.getTrackFormat(track)
        // For a file of 24 bits it asks for as many, which decoders need not have. PCM itself is as the file has it.
        if (mimeOf(encoded) != MediaFormat.MIMETYPE_AUDIO_RAW) encoded.setInteger(MediaFormat.KEY_PCM_ENCODING, ENCODING_PCM_16BIT)
        codec = MediaCodec.createDecoderByType(mimeOf(encoded))
        try {
            codec.configure(encoded, null, null, 0)
            codec.start()
        } catch (failure: Exception) {
            codec.release()
            throw failure
        }
    }

    private fun mimeOf(format: MediaFormat) = format.getString(MediaFormat.KEY_MIME).orEmpty()

    /** Samples in a direct buffer, which are valid until the next call. Null at the end. */
    fun next(): ByteBuffer? {
        given?.let { codec.releaseOutputBuffer(it, false) }
        given = null
        while (!isDecoded) {
            if (!isRead) feed()
            val index = codec.dequeueOutputBuffer(info, WAIT_MICROS)
            if (index == MediaCodec.INFO_OUTPUT_FORMAT_CHANGED) format = formatOf(codec.outputFormat)
            if (index < 0) continue
            given = index
            isDecoded = info.flags and BUFFER_FLAG_END_OF_STREAM != 0
            if (info.size > 0) return codec.getOutputBuffer(index)
            codec.releaseOutputBuffer(index, false)
            given = null
        }
        return null
    }

    private fun feed() {
        val index = codec.dequeueInputBuffer(0)
        if (index < 0) return
        val size = file.readSampleData(checkNotNull(codec.getInputBuffer(index)), 0)
        isRead = size < 0
        if (isRead) return codec.queueInputBuffer(index, 0, 0, 0, BUFFER_FLAG_END_OF_STREAM)
        codec.queueInputBuffer(index, 0, size, file.sampleTime, 0)
        file.advance()
    }

    private fun formatOf(decoded: MediaFormat) = AudioFormat(
        decoded.getInteger(MediaFormat.KEY_SAMPLE_RATE),
        decoded.getInteger(MediaFormat.KEY_CHANNEL_COUNT),
        // Media3 has the numbers of Android.
        if (decoded.containsKey(MediaFormat.KEY_PCM_ENCODING)) decoded.getInteger(MediaFormat.KEY_PCM_ENCODING) else ENCODING_PCM_16BIT,
    )

    override fun close() = codec.release()

    private companion object {
        const val WAIT_MICROS = 10_000L
    }
}
