package app.baander.playback.sound

import android.net.Uri
import android.os.Process
import android.util.Log
import androidx.media3.common.audio.AudioProcessor
import androidx.media3.common.audio.AudioProcessor.AudioFormat
import androidx.media3.common.audio.AudioProcessor.StreamMetadata
import androidx.media3.common.audio.ChannelMixingAudioProcessor
import androidx.media3.common.audio.ChannelMixingMatrix
import androidx.media3.datasource.okhttp.OkHttpDataSource
import androidx.media3.exoplayer.audio.ToFloatPcmAudioProcessor
import androidx.media3.exoplayer.source.BundledExtractorsAdapter
import androidx.media3.exoplayer.source.ProgressiveMediaExtractor
import androidx.media3.extractor.DefaultExtractorsFactory
import androidx.media3.extractor.Extractor.RESULT_END_OF_INPUT
import androidx.media3.extractor.PositionHolder
import androidx.media3.inspector.MediaExtractorCompat
import app.baander.client.Loudness
import app.baander.client.LoudnessAnswer
import app.baander.client.LoudnessMeasuring
import java.nio.ByteBuffer
import java.util.concurrent.Executors
import kotlin.math.sqrt
import okhttp3.Call

/**
 * Measures how loud songs are, one after the other on a thread of its own. A measurement downloads the whole song once
 * more, so there is none on a metered connection, and none while the person has normalization off, when nobody would
 * hear a difference. The core asks again when the song starts the next time.
 *
 * Both questions are put on the service's thread, before each song. [SoundProcessor.isNormalizing] answers the second.
 */
class LoudnessService(
    private val http: Call.Factory, private val isMetered: () -> Boolean, private val isNormalizing: () -> Boolean,
) : LoudnessMeasuring {
    private val songs = Executors.newSingleThreadExecutor { work ->
        Thread({
            Process.setThreadPriority(Process.THREAD_PRIORITY_BACKGROUND)
            work.run()
        }, "loudness")
    }

    override fun measure(url: String, answer: LoudnessAnswer) = songs.execute { answer.measured(loudnessOf(url)) }

    internal fun loudnessOf(url: String): Loudness? {
        if (!isNormalizing() || isMetered()) return null
        val file = WholeSong(BundledExtractorsAdapter(DefaultExtractorsFactory()))
        val extractor = MediaExtractorCompat(file, OkHttpDataSource.Factory(http))
        return try {
            extractor.setDataSource(Uri.parse(url), 0)
            DecodedSong(extractor).use(::loudnessOf).takeIf { file.hasEnded }
        } catch (failure: Exception) {
            // Its words may have the address in them.
            Log.w("Loudness", "A song could not be measured: ${failure.javaClass.simpleName}")
            null
        } finally {
            extractor.release()
        }
    }

    private fun loudnessOf(song: DecodedSong): Loudness? {
        var samples = song.next()
        val format = song.format
        val input = MeterInput(format)
        return Loudness.measured(format.sampleRate, input.channels) { meter ->
            while (true) {
                meter.write(input.of(samples ?: break))
                samples = song.next()
                // The meter takes one format from the beginning to the end.
                if (song.format != format) return@measured false
            }
            true
        }
    }
}

/**
 * Tells whether a song was read to its end, because MediaExtractorCompat takes a connection that breaks for the end too,
 * and the loudness of a part would be kept as that of the whole.
 *
 * It ends once. MediaExtractorCompat goes on reading, and the extractor of FLAC then gives its last frame again each time.
 */
private class WholeSong(private val file: ProgressiveMediaExtractor) : ProgressiveMediaExtractor by file {
    var hasEnded = false
        private set

    override fun read(positionHolder: PositionHolder): Int {
        val result = if (hasEnded) RESULT_END_OF_INPUT else file.read(positionHolder)
        hasEnded = result == RESULT_END_OF_INPUT
        return result
    }
}

/** Makes what the meter takes of decoded samples: 32-bit floats of [MOST_CHANNELS] at most. */
private class MeterInput(format: AudioFormat) {
    private val steps: List<AudioProcessor>
    val channels: Int

    init {
        var output = format
        steps = buildList {
            if (format.channelCount > MOST_CHANNELS) add(ChannelMixingAudioProcessor().apply { putChannelMixingMatrix(toStereo(format.channelCount)) })
            add(ToFloatPcmAudioProcessor())
        }.onEach { step ->
            val made = step.configure(output)
            if (step.isActive) output = made
            step.flush(StreamMetadata.DEFAULT)
        }.filter(AudioProcessor::isActive)
        channels = output.channelCount
    }

    fun of(samples: ByteBuffer): ByteBuffer = steps.fold(samples) { input, step ->
        step.queueInput(input)
        step.output
    }

    private companion object {
        const val MOST_CHANNELS = 6

        /** Android's order: front, centre, low frequencies, back, and then the middle of the back or the two sides. */
        fun toStereo(channels: Int): ChannelMixingMatrix {
            val part = sqrt(0.5f)
            val five = floatArrayOf(1f, 0f, 0f, 1f, part, part, 0f, 0f, part, 0f, 0f, part)
            return ChannelMixingMatrix(channels, 2, five + if (channels == 7) floatArrayOf(0.5f, 0.5f) else floatArrayOf(part, 0f, 0f, part))
        }
    }
}
