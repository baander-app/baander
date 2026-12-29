package app.baander.client

import java.nio.ByteBuffer
import java.nio.ByteOrder
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test

/** The way of samples and stages into the native chain. What the stages do is tested beside the core's equalizer, in C++. */
internal class SoundChainTest {
    private val stages = listOf(
        SoundStage.Gain(0.5),
        SoundStage.Biquad(1.0, 0.1, 0.2, 0.3, 0.4),
        SoundStage.Compressor(-24.0, 4.0, 6.0, 10.0, 200.0),
        SoundStage.ChannelMatrix(0.75, -0.25),
        SoundStage.Limiter(0.891251),
    )

    private fun buffer(size: Int): ByteBuffer = ByteBuffer.allocateDirect(size).order(ByteOrder.nativeOrder())
    private fun samples(vararg values: Int): ByteBuffer = buffer(values.size * 2).apply { values.forEach { putShort(it.toShort()) } }.flip() as ByteBuffer
    private fun ByteBuffer.values(): List<Int> = (0 until position() / 2).map { getShort(it * 2).toInt() }

    @Test
    fun `the stages have the numbers of the C interface`() {
        val named = listOf(
            SoundStage.Gain(factor = 0.5),
            SoundStage.Biquad(b0 = 1.0, b1 = 2.0, b2 = 3.0, a1 = 4.0, a2 = 5.0),
            SoundStage.Compressor(threshold = -20.0, ratio = 4.0, knee = 6.0, attack = 10.0, release = 200.0),
            SoundStage.ChannelMatrix(direct = 0.9, cross = 0.1),
            SoundStage.Limiter(limit = 0.8),
        )
        // The kind, then the values in the order of `baander_client.h`.
        val numbers = doubleArrayOf(
            1.0, 0.5, 0.0, 0.0, 0.0, 0.0,
            2.0, 1.0, 2.0, 3.0, 4.0, 5.0,
            3.0, -20.0, 4.0, 6.0, 10.0, 200.0,
            4.0, 0.9, 0.1, 0.0, 0.0, 0.0,
            5.0, 0.8, 0.0, 0.0, 0.0, 0.0,
        )
        assertArrayEquals(numbers, SoundStage.numbersOf(named), 0.0)
        assertEquals(named, SoundStage.listOf(numbers))
    }

    @Test
    fun `samples are read and written where the buffers stand`() {
        SoundChain(listOf(SoundStage.Gain(0.5), SoundStage.ChannelMatrix(1.0, 1.0)), 48_000, 2).use { chain ->
            val input = samples(1, 1, 1000, 2000, -3000, 0, 7, 7).apply { position(4).limit(12) }
            val output = buffer(10 + chain.delayInBytes).putShort(42)
            chain.process(input, output)
            assertEquals(12, input.position())
            // The chain holds them back, because a limiter would look ahead.
            assertEquals(listOf(42), output.values())
            chain.end(output)
            assertEquals(listOf(42, 1500, 1500, -1500, -1500), output.values())
        }
    }

    @Test
    fun `each channel is mixed with the one on the other side in Android's order`() {
        // Front, centre, low frequencies, back, back centre and side, as the bits of AudioFormat's masks are ordered.
        val opposite = mapOf(
            1 to listOf(0),
            2 to listOf(1, 0),
            3 to listOf(1, 0, 2),
            4 to listOf(1, 0, 3, 2),
            5 to listOf(1, 0, 2, 4, 3),
            6 to listOf(1, 0, 2, 3, 5, 4),
            7 to listOf(1, 0, 2, 3, 5, 4, 6),
            8 to listOf(1, 0, 2, 3, 5, 4, 7, 6),
        )
        opposite.forEach { (channels, others) ->
            SoundChain(listOf(SoundStage.ChannelMatrix(0.0, 1.0)), 48_000, channels).use { chain ->
                val output = buffer(channels * 2 + chain.delayInBytes)
                chain.process(samples(*IntArray(channels) { 100 * (it + 1) }), output)
                chain.end(output)
                assertEquals(others.map { 100 * (it + 1) }, output.values())
            }
        }
    }

    @Test
    fun `a change is heard after its fade`() {
        SoundChain(emptyList(), 48_000, 1).use { chain ->
            chain.change(listOf(SoundStage.Gain(0.5)))
            val output = buffer(9600)
            repeat(3) { chain.process(samples(*IntArray(4800) { 1000 }), output.clear() as ByteBuffer) }
            assertTrue(output.values().all { it == 500 })
        }
    }

    @Test
    fun `memory outside the buffers stays untouched`() {
        SoundChain(stages, 48_000, 2).use { chain ->
            thrownBy<IllegalArgumentException> { chain.process(samples(1, 2, 3, 4), buffer(6)) }
            thrownBy<IllegalArgumentException> { chain.process(ByteBuffer.allocate(4), buffer(4)) }
            thrownBy<IllegalArgumentException> { chain.end(buffer(chain.delayInBytes - 2)) }
        }
    }
}
