package app.baander.playback.sound

import androidx.media3.common.C
import androidx.media3.common.Timeline
import androidx.media3.common.audio.AudioProcessor
import androidx.media3.common.audio.AudioProcessor.AudioFormat
import androidx.media3.common.audio.AudioProcessor.StreamMetadata
import androidx.media3.common.audio.AudioProcessor.UnhandledAudioFormatException
import androidx.media3.common.audio.BaseAudioProcessor
import app.baander.client.ItemId
import app.baander.client.SoundChain
import app.baander.client.SoundStage
import java.nio.ByteBuffer
import java.util.TreeMap

/** Runs the core's sound stages in the audio sink of ExoPlayer, which gives processors 16-bit samples. */
class SoundProcessor : BaseAudioProcessor(), SoundStages {
    override val processor: AudioProcessor get() = this

    /** The item whose samples come, and the stages of those behind it. */
    private var item: ItemId = 0
    private val following = TreeMap<ItemId, List<SoundStage>>()

    @Volatile
    private var stages: List<SoundStage> = emptyList()

    /**
     * Whether the person has normalization on, which alone ends in a limiter. The core gives an item its stages before it
     * asks how loud the song is, so this answers in time for that question.
     */
    @Volatile
    var isNormalizing = false
        private set

    // Only the playback thread uses these.
    private var chain: SoundChain? = null
    private var chainStages: List<SoundStage> = emptyList()
    private var chainFormat = AudioFormat.NOT_SET
    private var hasEnded = false
    /** The song has ended, and the chain still holds the last frames of it. */
    private var isEndDue = false

    override fun apply(item: ItemId, stages: List<SoundStage>) {
        isNormalizing = stages.any { it is SoundStage.Limiter }
        synchronized(following) {
            if (item > this.item) following[item] = stages else if (item == this.item) this.stages = stages
        }
    }

    private fun begin(item: ItemId) = synchronized(following) {
        this.item = item
        following.remove(item)?.let { stages = it }
        following.headMap(item).clear()
    }

    /** It stays in the sink without any stage, because a sink takes no processor into a song that plays. */
    override fun onConfigure(inputAudioFormat: AudioFormat): AudioFormat = when {
        inputAudioFormat.encoding != C.ENCODING_PCM_16BIT -> throw UnhandledAudioFormatException(inputAudioFormat)
        inputAudioFormat.channelCount > SoundChain.MOST_CHANNELS -> AudioFormat.NOT_SET
        else -> inputAudioFormat
    }

    override fun onFlush(streamMetadata: StreamMetadata) {
        itemOf(streamMetadata)?.let(::begin)
        // The sink ends the stream before a song that follows, and not before a jump. It waits for the end of the song,
        // too, unless a jump comes meanwhile.
        if (!hasEnded || isEndDue || inputAudioFormat != chainFormat) closeChain()
        chainFormat = inputAudioFormat
        hasEnded = false
        isEndDue = false
    }

    private fun itemOf(stream: StreamMetadata): ItemId? {
        val period = stream.periodUid?.let { stream.timeline.getPeriodByUid(it, Timeline.Period()) } ?: return null
        return stream.timeline.getWindow(period.windowIndex, Timeline.Window()).mediaItem.mediaId.toLongOrNull()
    }

    override fun queueInput(inputBuffer: ByteBuffer) {
        if (!inputBuffer.hasRemaining()) return
        val output = replaceOutputBuffer(inputBuffer.remaining())
        currentChain().process(inputBuffer, output)
        output.flip()
    }

    private fun currentChain(): SoundChain {
        val wanted = stages
        val open = chain
        if (open != null && wanted != chainStages) open.change(wanted)
        chainStages = wanted
        return open ?: SoundChain(wanted, chainFormat.sampleRate, chainFormat.channelCount).also { chain = it }
    }

    /** A processor in front of this one makes the sink say so several times. */
    override fun onQueueEndOfStream() {
        if (hasEnded) return
        hasEnded = true
        isEndDue = chain != null
    }

    override fun isEnded() = super.isEnded() && !isEndDue

    /** The sink may still have a part of the last output when it ends the stream, so the end waits until that is taken. */
    override fun getOutput(): ByteBuffer {
        if (super.isEnded() && isEndDue) {
            isEndDue = false
            val ended = currentChain()
            val output = replaceOutputBuffer(ended.delayInBytes)
            ended.end(output)
            output.flip()
        }
        return super.getOutput()
    }

    override fun onReset() {
        closeChain()
        chainFormat = AudioFormat.NOT_SET
        isEndDue = false
    }

    private fun closeChain() {
        chain?.close()
        chain = null
    }
}
