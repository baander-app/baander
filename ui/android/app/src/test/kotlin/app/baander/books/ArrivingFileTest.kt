package app.baander.books

import java.io.IOException
import java.nio.ByteBuffer
import java.util.concurrent.CompletableFuture
import java.util.concurrent.ExecutionException
import java.util.concurrent.TimeUnit.MILLISECONDS
import java.util.concurrent.TimeUnit.SECONDS
import java.util.concurrent.TimeoutException
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test

/** A file between the thread of the network and that of the browser view. */
class ArrivingFileTest {
    private fun part(size: Int) = ByteBuffer.wrap(ByteArray(size) { (it % 251).toByte() })
    private fun <Value> elsewhere(work: () -> Value) = CompletableFuture.supplyAsync(work)
    private fun CompletableFuture<*>.isWaiting() = try {
        get(100, MILLISECONDS)
        false
    } catch (_: TimeoutException) {
        true
    }

    @Test
    fun aLargePictureNeverWaitsHereAsAWhole() {
        val file = ArrivingFile(isText = false)
        val pieces = 4_096
        val network = elsewhere {
            repeat(pieces) { file.take(part(PIECE)) }
            file.end(hasFailed = false)
        }
        assertTrue("The server waits for the reader.", network.isWaiting())
        var most = 0
        var read = 0
        val buffer = ByteArray(PIECE)
        while (true) {
            most = maxOf(most, file.waiting)
            val count = file.read(buffer)
            if (count < 0) break
            read += count
        }
        assertEquals(pieces * PIECE, read)
        assertTrue("$most bytes", most <= 300 * 1024)
        network.get(5, SECONDS)
    }

    @Test
    fun aPictureThatBreaksOffHasWhatHasCome() {
        val file = ArrivingFile(isText = false)
        file.take(part(5))
        file.end(hasFailed = true)
        assertEquals(5, file.read(ByteArray(10)))
        assertThrows(IOException::class.java) { file.read() }
    }

    @Test
    fun aTextIsThereAsAWholeOrNotAtAll() {
        val whole = ArrivingFile(isText = true)
        whole.take(ByteBuffer.wrap("<html>".encodeToByteArray()))
        val reading = elsewhere { whole.readBytes().decodeToString() }
        assertTrue("Half a section is none.", reading.isWaiting())
        whole.take(ByteBuffer.wrap("</html>".encodeToByteArray()))
        whole.end(hasFailed = false)
        assertEquals("<html></html>", reading.get(5, SECONDS))

        val broken = ArrivingFile(isText = true)
        broken.take(ByteBuffer.wrap("<html>".encodeToByteArray()))
        broken.end(hasFailed = true)
        assertEquals(-1, broken.read())
    }

    @Test
    fun whoeverClosesAFileFreesTheThreadThatBringsIt() {
        var closed = 0
        val file = ArrivingFile(isText = false).also { it.onClose { closed++ } }
        val network = elsewhere { repeat(1_000) { file.take(part(PIECE)) } }
        assertTrue(network.isWaiting())
        file.close()
        val failure = assertThrows(ExecutionException::class.java) { network.get(5, SECONDS) }
        assertTrue("${failure.cause}", failure.cause is IOException)
        assertEquals(1, closed)
    }

    private companion object {
        const val PIECE = 8 * 1024
    }
}
