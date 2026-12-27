package app.baander.client

import java.nio.ByteBuffer

/**
 * Processes one stream of decoded 16-bit samples with the sound stages of the core, on one thread at a time. A jump
 * needs a new chain, and a song that follows without a gap goes on with that of the song before it.
 */
class SoundChain(sound: List<SoundStage>, sampleRate: Int, channels: Int) : AutoCloseable {
    private var chain = Native.createSoundChain(SoundStage.numbersOf(sound), sampleRate, channels)

    /** Fades to this sound within a tenth of a second, without a click. */
    fun change(sound: List<SoundStage>) = Native.changeSound(chain, SoundStage.numbersOf(sound))

    /**
     * Reads all of the input, which has whole frames, and writes as many. Both are direct buffers in the byte order of the
     * device, so the samples are read and written where they are.
     */
    fun process(input: ByteBuffer, output: ByteBuffer) {
        require(input.isDirect && output.isDirect) { "Sound is processed in direct buffers only." }
        val size = input.remaining()
        require(output.remaining() >= size) { "The output is smaller than the input." }
        Native.processSound(chain, input, input.position(), size / Short.SIZE_BYTES, output, output.position())
        input.position(input.limit())
        output.position(output.position() + size)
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
