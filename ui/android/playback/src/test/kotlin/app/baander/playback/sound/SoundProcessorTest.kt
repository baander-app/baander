package app.baander.playback.sound

import androidx.media3.common.C
import androidx.media3.common.MediaItem
import androidx.media3.common.audio.AudioProcessingPipeline
import androidx.media3.common.audio.AudioProcessor
import androidx.media3.common.audio.AudioProcessor.AudioFormat
import androidx.media3.common.audio.AudioProcessor.StreamMetadata
import androidx.media3.common.audio.BaseAudioProcessor
import androidx.media3.exoplayer.source.SinglePeriodTimeline
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.ItemId
import app.baander.client.SoundChain
import app.baander.client.SoundStage
import com.google.common.collect.ImmutableList
import java.nio.ByteBuffer
import java.nio.ByteOrder
import kotlin.math.PI
import kotlin.math.abs
import kotlin.math.sin
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

/** The order in which ExoPlayer's sink calls its processors is that of DefaultAudioSink. */
@RunWith(AndroidJUnit4::class)
class SoundProcessorTest private constructor(before: List<AudioProcessor>) {
    constructor() : this(emptyList())

    private val processor = SoundProcessor()
    private val sink = AudioProcessingPipeline(ImmutableList.copyOf(before + processor))
    private val stereo = AudioFormat(48_000, 2, C.ENCODING_PCM_16BIT)

    /** A bass that rings, and a limiter that has work to do and looks into the next song. */
    private val deep = listOf(SoundStage.Biquad(1.0136, -1.9956, 0.9822, -1.9956, 0.9959), SoundStage.Limiter(0.3))
    private val half = listOf(SoundStage.Gain(0.5))

    private val tone = List(48_000) { (16_000 * sin(2 * PI * 60 * (it / 2) / 48_000)).toInt() }
    private val first = tone.take(20_002)
    private val second = tone.drop(20_002)

    private fun begin(item: ItemId, format: AudioFormat = stereo) {
        sink.configure(format)
        val media = SinglePeriodTimeline(C.TIME_UNSET, true, false, false, null, MediaItem.Builder().setMediaId("$item").build())
        sink.flush(StreamMetadata.Builder().setTimeline(media).setPeriodUid(media.getUidOfPeriod(0)).build())
    }

    private fun play(samples: List<Int>): List<Int> = samples.chunked(1802).flatMap { part ->
        val buffer = ByteBuffer.allocateDirect(part.size * 2).order(ByteOrder.nativeOrder())
        part.forEach { buffer.putShort(it.toShort()) }
        buffer.flip()
        buildList { while (buffer.hasRemaining()) { sink.queueInput(buffer); addAll(drained()) } }
    }

    private fun end(): List<Int> {
        sink.queueEndOfStream()
        return drained().also { assertTrue(sink.isEnded) }
    }

    private fun drained(): List<Int> = buildList {
        while (true) sink.output.takeIf { it.hasRemaining() }?.let { while (it.hasRemaining()) add(it.getShort().toInt()) } ?: break
    }

    /** One stream without interruption. */
    private fun alone(stages: List<SoundStage>, samples: List<Int>, format: AudioFormat = stereo): List<Int> {
        val other = SoundProcessorTest()
        other.processor.apply(1, stages)
        other.begin(1, format)
        return other.play(samples) + other.end()
    }

    private fun half(samples: List<Int>) = samples.map { Math.rint(it / 2.0).toInt() }

    @Test
    fun `without stages the samples stay as they are`() {
        begin(1)
        assertEquals(tone, play(tone) + end())
    }

    @Test
    fun `a song that follows goes on with the filters of the one before it`() {
        processor.apply(1, deep)
        begin(1)
        val heard = play(first) + end()
        begin(2)
        assertEquals(first.size, heard.size)
        val whole = heard + play(second) + end()
        val uncut = alone(deep, tone)
        assertEquals(uncut.size, whole.size)
        // The limiter wrote the end of the first song before it knew the second one, and goes over to it within 5 ms.
        assertEquals(uncut.take(first.size - 480), whole.take(first.size - 480))
        assertEquals(uncut.drop(first.size + 480), whole.drop(first.size + 480))
        assertTrue(uncut.zip(whole).all { (one, other) -> abs(one - other) < 1000 })
    }

    @Test
    fun `output that nobody has taken yet comes before the end of the song`() {
        processor.apply(1, half)
        begin(1)
        val buffer = ByteBuffer.allocateDirect(first.size * 2).order(ByteOrder.nativeOrder())
        first.forEach { buffer.putShort(it.toShort()) }
        buffer.flip()
        sink.queueInput(buffer)
        // The output of the device is full, so the sink holds a part of it.
        val held = sink.output
        val taken = List(1000) { held.getShort().toInt() }
        sink.queueEndOfStream()
        assertFalse(sink.isEnded)
        val rest = List(held.remaining() / 2) { held.getShort().toInt() }
        assertEquals(half(first), taken + rest + drained())
        assertTrue(sink.isEnded)
    }

    @Test
    fun `a processor in front of it ends the song once`() {
        // As the one that cuts off what an encoder has added. It ends its own stream later than the sink does.
        val slow = object : BaseAudioProcessor() {
            private val waiting = ArrayDeque<ByteBuffer>()
            override fun onConfigure(inputAudioFormat: AudioFormat) = inputAudioFormat
            override fun queueInput(inputBuffer: ByteBuffer) {
                val copy = ByteBuffer.allocateDirect(inputBuffer.remaining()).order(ByteOrder.nativeOrder()).put(inputBuffer)
                waiting.add(copy.flip() as ByteBuffer)
            }
            override fun isEnded() = super.isEnded() && waiting.isEmpty()
            override fun getOutput(): ByteBuffer = waiting.removeFirstOrNull() ?: super.getOutput()
        }
        val test = SoundProcessorTest(listOf(slow))
        test.processor.apply(1, half)
        test.begin(1)
        assertEquals(half(tone), test.play(tone) + test.end())
    }

    @Test
    fun `a jump starts the filters anew`() {
        processor.apply(1, deep)
        begin(1)
        play(first)
        begin(1)
        assertEquals(alone(deep, second), play(second) + end())
    }

    @Test
    fun `a jump before the end of the song is taken starts the filters anew`() {
        processor.apply(1, deep)
        begin(1)
        play(first)
        // The output of the device is full, so nobody takes it.
        sink.queueEndOfStream()
        begin(1)
        assertEquals(alone(deep, second), play(second) + end())
    }

    @Test
    fun `another format starts the filters anew`() {
        processor.apply(1, deep)
        begin(1)
        play(first)
        end()
        val mono = AudioFormat(48_000, 1, C.ENCODING_PCM_16BIT)
        begin(2, mono)
        assertEquals(alone(deep, second, mono), play(second) + end())
    }

    @Test
    fun `stages wait for the first sample of their song`() {
        processor.apply(1, emptyList())
        processor.apply(2, half)
        begin(1)
        assertEquals(first, play(first) + end())
        begin(2)
        // The new sound fades in within a tenth of a second.
        assertEquals(half(second).drop(9600), (play(second) + end()).drop(9600))
    }

    @Test
    fun `stages change during a song`() {
        begin(7)
        val heard = play(first)
        processor.apply(7, half)
        val changed = heard + play(second)
        // Of a song that has passed.
        processor.apply(6, emptyList())
        val whole = changed + play(first) + end()
        assertEquals(first, whole.take(first.size))
        assertEquals((half(second) + half(first)).drop(10_080), whole.drop(first.size + 10_080))
    }

    @Test
    fun `a limiter tells that normalization is on`() {
        assertFalse(processor.isNormalizing)
        processor.apply(1, deep)
        assertTrue(processor.isNormalizing)
        processor.apply(1, half)
        assertFalse(processor.isNormalizing)
    }

    @Test
    fun `more channels than the stages take pass by`() {
        val wide = AudioFormat(48_000, SoundChain.MOST_CHANNELS + 2, C.ENCODING_PCM_16BIT)
        assertEquals(AudioFormat.NOT_SET, processor.configure(wide))
        assertFalse(processor.isActive)
    }

    @Test
    fun `the last sound survives a reset of the sink`() {
        processor.apply(1, half)
        begin(1)
        play(first)
        sink.reset()
        begin(1)
        assertEquals(half(second), play(second) + end())
    }
}
