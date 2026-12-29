package app.baander.client

import java.nio.ByteBuffer

/**
 * Processes the decoded 16-bit samples of one song after another with the sound stages of the core, on one thread at a
 * time. It holds the first frames of a song back until [end]. A song that follows without a gap goes on with the chain,
 * and a jump needs a new one.
 */
class SoundChain(sound: List<SoundStage>, sampleRate: Int, channels: Int) : AutoCloseable {
    private val frameSize = channels * Short.SIZE_BYTES
    private var chain = Native.createSoundChain(SoundStage.numbersOf(sound), sampleRate, channels)

    /** What [end] writes at most. */
    val delayInBytes = Native.soundDelay(chain) * frameSize

    /** Fades to this sound within a tenth of a second, without a click. */
    fun change(sound: List<SoundStage>) = Native.changeSound(chain, SoundStage.numbersOf(sound))

    /**
     * Reads all of the input, which has whole frames, and writes no more. Both are direct buffers in the byte order of the
     * device, so the samples are read and written where they are.
     */
    fun process(input: ByteBuffer, output: ByteBuffer) {
        require(input.isDirect && output.isDirect) { "Sound is processed in direct buffers only." }
        val size = input.remaining()
        require(output.remaining() >= size) { "The output is smaller than the input." }
        val written = Native.processSound(chain, input, input.position(), size / frameSize, output, output.position())
        input.position(input.limit())
        output.position(output.position() + written * frameSize)
    }

    /** Writes the frames that the song still lacks. */
    fun end(output: ByteBuffer) {
        require(output.isDirect && output.remaining() >= delayInBytes) { "The output does not take the end of a song." }
        output.position(output.position() + Native.endSound(chain, output, output.position()) * frameSize)
    }

    override fun close() {
        Native.destroySoundChain(chain)
        chain = 0
    }

    /** Media3 does not reset a processor that the last item had no use for, so nobody closes its chain. */
    protected fun finalize() = close()

    companion object {
        const val MOST_CHANNELS = 8
    }
}
