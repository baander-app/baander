package app.baander.playback

import androidx.media3.common.C
import androidx.media3.common.Format
import androidx.media3.common.MediaItem
import androidx.media3.common.MimeTypes
import androidx.media3.exoplayer.audio.AudioSink
import androidx.media3.exoplayer.source.MediaSource.MediaPeriodId
import androidx.media3.exoplayer.source.SinglePeriodTimeline
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.lang.reflect.Proxy
import java.nio.ByteBuffer
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class MusicSinkTest {
    private val configured = mutableListOf<AudioSink.AudioSinkConfig>()

    /** The bytes that have reached the output. */
    private var written = 0

    /** An output that could decode everything itself, a receiver for example. */
    private val sink = MusicSink(
        Proxy.newProxyInstance(javaClass.classLoader, arrayOf(AudioSink::class.java)) { _, method, arguments ->
            when (method.name) {
                "supportsFormat" -> true
                "getFormatSupport" -> AudioSink.SINK_FORMAT_SUPPORTED_DIRECTLY
                "configure" -> configured.add(arguments.first() as AudioSink.AudioSinkConfig).let { null }
                "handleBuffer" -> {
                    written += (arguments.first() as ByteBuffer).remaining()
                    true
                }
                else -> null
            }
        } as AudioSink,
    )

    private fun samples(padding: Int = 13) = Format.Builder().setSampleMimeType(MimeTypes.AUDIO_RAW).setPcmEncoding(C.ENCODING_PCM_16BIT)
        .setChannelCount(2).setSampleRate(44_100).setEncoderDelay(1024).setEncoderPadding(padding).build()

    private fun configure(song: String, format: Format = samples()) =
        sink.configure(AudioSink.AudioSinkConfig.Builder(format).setMediaPeriodId(MediaPeriodId(song)).build())

    @Test
    fun `music reaches the output decoded, whatever the output could decode`() {
        val dolby = Format.Builder().setSampleMimeType(MimeTypes.AUDIO_AC3).build()
        assertFalse(sink.supportsFormat(dolby))
        assertEquals(AudioSink.SINK_FORMAT_UNSUPPORTED, sink.getFormatSupport(dolby))
        assertTrue(sink.supportsFormat(samples()))
    }

    @Test
    fun `a decoder that names its format twice does not have the start of the song cut twice`() {
        configure("one")
        configure("one")
        assertEquals(1, configured.size)
    }

    @Test
    fun `another song, another format and a jump are news to the output`() {
        configure("one")
        configure("two")
        configure("two", samples(padding = 329))
        assertEquals(3, configured.size)
        sink.flush()
        configure("two", samples(padding = 329))
        assertEquals(4, configured.size)
    }

    /** How many of 1000 samples that begin at 90 milliseconds are heard of a Vorbis song of 100 milliseconds. */
    private fun heard(isSeekable: Boolean): Int {
        val timeline = SinglePeriodTimeline(100_000, isSeekable, false, false, null, MediaItem.EMPTY)
        val format = samples(padding = 0).buildUpon().setCustomData(EndsInsidePacket).build()
        val config = AudioSink.AudioSinkConfig.Builder(format).setTimeline(timeline).setMediaPeriodId(MediaPeriodId(timeline.getUidOfPeriod(0)))
        sink.configure(config.build())
        sink.handleBuffer(ByteBuffer.allocate(4000), 90_000, 1)
        return written / 4
    }

    @Test
    fun `a Vorbis song stops where its file ends`() = assertEquals(441, heard(isSeekable = true))

    @Test
    fun `an estimated duration cuts nothing off`() = assertEquals(1000, heard(isSeekable = false))
}
