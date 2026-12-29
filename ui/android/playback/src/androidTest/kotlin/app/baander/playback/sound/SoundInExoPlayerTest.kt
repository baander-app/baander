package app.baander.playback.sound

import android.content.Context
import android.os.Handler
import android.os.Looper
import androidx.media3.common.C
import androidx.media3.common.MediaItem
import androidx.media3.common.Player
import androidx.media3.exoplayer.DefaultRenderersFactory
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.audio.AudioSink
import androidx.media3.exoplayer.audio.DefaultAudioSink
import androidx.media3.exoplayer.audio.TeeAudioProcessor
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.client.ItemId
import app.baander.client.SoundStage
import java.io.ByteArrayOutputStream
import java.nio.ByteBuffer
import java.nio.ByteOrder
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlin.math.PI
import kotlin.math.abs
import kotlin.math.sin
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

/** Two songs that were cut from one tone, played by a real sink one after the other. */
@RunWith(AndroidJUnit4::class)
class SoundInExoPlayerTest {
    private val context = ApplicationProvider.getApplicationContext<Context>()
    private val sound = SoundProcessor()
    private val heard = ByteArrayOutputStream()

    private val renderers = object : DefaultRenderersFactory(context) {
        override fun buildAudioSink(context: Context, enableFloatOutput: Boolean, enableAudioOutputPlaybackParams: Boolean): AudioSink =
            DefaultAudioSink.Builder(context).setAudioProcessors(arrayOf(sound.processor, TeeAudioProcessor(recorder))).build()
    }

    private val recorder = object : TeeAudioProcessor.AudioBufferSink {
        override fun flush(sampleRateHz: Int, channelCount: Int, encoding: @C.PcmEncoding Int) = Unit
        override fun handleBuffer(buffer: ByteBuffer) = heard.write(ByteArray(buffer.remaining()).also(buffer::get))
    }

    private fun gain(factor: Double) = listOf(SoundStage.Gain(factor))
    private fun song(id: ItemId, name: String) = MediaItem.Builder().setMediaId("$id").setUri("asset:///$name").build()

    /** The left channel of both songs, by the factor that it has of the tone at its loudest around this frame. */
    private fun play(): (IntRange) -> Double {
        val ended = CountDownLatch(1)
        val main = Handler(Looper.getMainLooper())
        lateinit var player: ExoPlayer
        main.post {
            // The files belong to the tests' own package.
            val media = InstrumentationRegistry.getInstrumentation().context
            player = ExoPlayer.Builder(media, renderers).build().apply {
                addListener(object : Player.Listener {
                    override fun onPlaybackStateChanged(playbackState: Int) {
                        if (playbackState == Player.STATE_ENDED) ended.countDown()
                    }
                })
                setMediaItems(listOf(song(11, "first.flac"), song(12, "second.flac")))
                prepare()
                play()
            }
        }
        assertTrue("Playback has not ended.", ended.await(30, TimeUnit.SECONDS))
        CountDownLatch(1).also { released -> main.post { player.release(); released.countDown() } }.await()
        val samples = ByteBuffer.wrap(heard.toByteArray()).order(ByteOrder.LITTLE_ENDIAN).asShortBuffer()
        assertEquals(110_250, samples.remaining() / 2)
        return { frames ->
            frames.maxOf { abs(samples[it * 2].toInt()) } / frames.maxOf { abs(16_384 * sin(2 * PI * 440 * it / 44_100)) }
        }
    }

    @Test
    fun eachSongHasItsOwnSound() {
        sound.apply(11, gain(0.5))
        sound.apply(12, gain(0.25))
        val factor = play()
        assertEquals(0.5, factor(0..CUT - 1), 0.001)
        // It has faded within a tenth of a second.
        assertEquals(0.25, factor(CUT + 4700..110_000), 0.001)
    }

    @Test
    fun aSongWithoutItsOwnSoundKeepsThatOfTheOneBefore() {
        sound.apply(11, gain(0.5))
        val factor = play()
        assertEquals(0.5, factor(0..CUT - 1), 0.001)
        assertEquals(0.5, factor(CUT..110_000), 0.001)
    }

    private companion object {
        /** The frames of the first song. */
        const val CUT = 57_331
    }
}
