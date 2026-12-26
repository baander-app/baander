package app.baander.client

import java.nio.ByteBuffer

/** Measures how loud songs are, so that the core can play them equally loud. */
fun interface LoudnessMeasuring {
    /**
     * Has the media at this address decoded on another thread and measured with [Loudness.measured], one after the
     * other, and reports to [answer]. The address may be signed, so it goes into no log.
     */
    fun measure(url: String, answer: LoudnessAnswer)
}

/** How loud a whole track is, by ITU-R BS.1770-4. */
data class Loudness(
    val integratedLufs: Double, val samplePeakDbfs: Double, val truePeakDbtp: Double, val sampleRate: Int, val channels: Int,
) {
    /** In the order in which they cross to native code. */
    internal val numbers: DoubleArray
        get() = doubleArrayOf(integratedLufs, samplePeakDbfs, truePeakDbtp, sampleRate.toDouble(), channels.toDouble())

    companion object {
        /**
         * Measures decoded samples, on any thread. The source writes them to its sink in parts of any length on the same
         * thread, and answers false when it could not read all of the media.
         *
         * Null for such a source, for less than 400 ms, and for a sample rate or a number of channels that the meter does
         * not take. It takes six channels at most, and the app mixes wider sound down to stereo.
         */
        fun measured(sampleRate: Int, channels: Int, source: (SampleSink) -> Boolean): Loudness? =
            Native.measureLoudness(sampleRate, channels, SampleSource(source))?.let { (lufs, samplePeak, truePeak, rate, count) ->
                Loudness(lufs, samplePeak, truePeak, rate.toInt(), count.toInt())
            }
    }
}

/** Takes decoded samples during the call that got it, and not after it. */
class SampleSink internal constructor(private val sink: Long) {
    /**
     * Adds whole frames of 32-bit floats at full scale 1.0, interleaved in the order L, R, C, LFE, Ls, Rs. The buffer is a
     * direct one in the byte order of the device, as decoders have it, so the meter reads the samples where they are.
     */
    fun write(samples: ByteBuffer) {
        require(samples.isDirect) { "Samples are measured from direct buffers only." }
        Native.writeSamples(sink, samples, samples.position(), samples.remaining() / Float.SIZE_BYTES)
    }
}

/** Native code finds the method by its name. */
internal class SampleSource(private val source: (SampleSink) -> Boolean) {
    fun writeTo(sink: Long): Boolean = source(SampleSink(sink))
}
