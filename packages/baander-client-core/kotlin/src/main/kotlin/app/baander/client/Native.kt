package app.baander.client

import java.nio.ByteBuffer

/** The C interface of the client core. A client is the address that [create] returned, and its functions run on its one thread. */
internal object Native {
    init {
        System.loadLibrary("baander-client-jni")
    }

    /** 0 when there is no key store. The core holds [callbacks] until it has ended. */
    @JvmStatic external fun create(
        callbacks: Callbacks, keyStores: Int, plays: Boolean, abilities: Int, device: ByteArray, household: Boolean, pins: Boolean,
        measures: Boolean,
    ): Long
    @JvmStatic external fun destroy(client: Long)
    @JvmStatic external fun run(client: Long)

    @JvmStatic external fun call(client: Long, name: ByteArray, parameters: ByteArray, body: ByteArray, type: ByteArray): Long
    @JvmStatic external fun callForFile(client: Long, name: ByteArray, parameters: ByteArray): Long
    @JvmStatic external fun watch(client: Long, name: ByteArray, parameters: ByteArray): Long
    @JvmStatic external fun tell(client: Long, id: Long, command: Int)
    @JvmStatic external fun cancel(client: Long, id: Long)

    /** Each name of a header is followed by its value. */
    @JvmStatic external fun httpHead(client: Long, request: Long, status: Int, headers: Array<ByteArray>)
    @JvmStatic external fun httpBody(client: Long, request: Long, bytes: ByteArray)
    @JvmStatic external fun httpBodyDirect(client: Long, request: Long, buffer: ByteBuffer, position: Int, count: Int)
    @JvmStatic external fun httpDone(client: Long, request: Long, error: Int, detail: ByteArray)

    @JvmStatic external fun socketOpened(client: Long, socket: Long)
    @JvmStatic external fun socketReceived(client: Long, socket: Long, text: ByteArray)
    @JvmStatic external fun socketEnded(client: Long, socket: Long, failed: Boolean, reason: ByteArray)

    @JvmStatic external fun playerEvent(client: Long, event: Int, id: Long, value: Double)
    /** Each name is followed by its label. */
    @JvmStatic external fun playerOutputs(client: Long, outputs: Array<ByteArray>)
    /**
     * A track is its kind, stream, channels and flags in [trackNumbers] and its language, title and codec in
     * [trackTexts], a chapter its start and end in [chapterTimes] and its title.
     */
    @JvmStatic external fun playerContents(
        client: Long, item: Long, trackNumbers: IntArray, trackTexts: Array<ByteArray>, chapterTimes: DoubleArray, chapterTitles: Array<ByteArray>,
    )

    /** The numbers of a [Loudness], or null. */
    @JvmStatic external fun loudnessMeasured(client: Long, measurement: Long, loudness: DoubleArray?)

    // These belong to no client and run on any thread.

    /** The numbers of a [Loudness], or null. What the source throws goes on to the caller. */
    @JvmStatic external fun measureLoudness(sampleRate: Int, channels: Int, source: SampleSource): DoubleArray?
    /** The position is in bytes and the count in samples. */
    @JvmStatic external fun writeSamples(sink: Long, buffer: ByteBuffer, position: Int, count: Int)

    // A sound chain is the address that createSoundChain() returned.

    @JvmStatic external fun createSoundChain(sound: DoubleArray, sampleRate: Int, channels: Int): Long
    @JvmStatic external fun destroySoundChain(chain: Long)
    @JvmStatic external fun changeSound(chain: Long, sound: DoubleArray)
    /** In frames, as the counts below. */
    @JvmStatic external fun soundDelay(chain: Long): Int
    /** The positions are in bytes. Returns how many frames it wrote, as [endSound] does. */
    @JvmStatic external fun processSound(chain: Long, input: ByteBuffer, position: Int, frames: Int, output: ByteBuffer, outputPosition: Int): Int
    @JvmStatic external fun endSound(chain: Long, output: ByteBuffer, position: Int): Int
}
