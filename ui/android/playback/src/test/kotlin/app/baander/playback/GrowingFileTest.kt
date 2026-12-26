package app.baander.playback

import android.net.Uri
import androidx.media3.common.C
import androidx.media3.datasource.DataSpec
import androidx.test.ext.junit.runners.AndroidJUnit4
import java.io.FileNotFoundException
import java.io.InterruptedIOException
import java.nio.ByteBuffer
import java.util.concurrent.CompletableFuture
import java.util.concurrent.ExecutionException
import java.util.concurrent.TimeUnit
import kotlin.concurrent.thread
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class GrowingFileTest {
    @get:Rule
    val folder = TemporaryFolder()
    private val file by lazy { GrowingFile(folder.root) }
    private var asked = 0

    private fun source(whole: Boolean = false) = GrowingFileSource(file, whole) { asked++ }
    private fun from(position: Long) = DataSpec.Builder().setUri(Uri.EMPTY).setPosition(position).build()
    private fun add(vararg bytes: Byte) = file.add(ByteBuffer.wrap(bytes))

    private fun GrowingFileSource.next(): List<Byte>? {
        val target = ByteArray(8)
        val count = read(target, 2, 4)
        return if (count == C.RESULT_END_OF_INPUT) null else target.drop(2).take(count)
    }

    /** What another thread gets, once it waits for it. */
    private fun <Value> waiting(read: () -> Value): CompletableFuture<Value> {
        val answer = CompletableFuture<Value>()
        val reader = thread {
            try {
                answer.complete(read())
            } catch (failure: Throwable) {
                answer.completeExceptionally(failure)
            }
        }
        while (reader.state != Thread.State.WAITING) check(reader.isAlive) { "It does not wait: $answer" }
        return answer
    }

    private fun <Value> CompletableFuture<Value>.now(): Value = get(5, TimeUnit.SECONDS)

    @Test
    fun `a reader gets what is there, waits for the rest and ends with the file`() {
        add(1, 2, 3, 4, 5)
        val source = source()
        assertEquals(C.LENGTH_UNSET.toLong(), source.open(from(0)))
        assertEquals(listOf<Byte>(1, 2, 3, 4), source.next())
        assertEquals(listOf<Byte>(5), source.next())
        val rest = waiting { source.next() }
        add(6, 7)
        assertEquals(listOf<Byte>(6, 7), rest.now())
        val end = waiting { source.next() }
        file.end(whole = true)
        assertEquals(null, end.now())
    }

    @Test
    fun `a file that is to begin elsewhere opens when it is whole and says how long it is`() {
        add(1, 2, 3)
        val opened = waiting { source(whole = true).open(from(1)) }
        add(4)
        assertFalse(opened.isDone)
        file.end(whole = true)
        assertEquals(3L, opened.now())
        assertEquals("A whole file always says it.", 4L, source().open(from(0)))
    }

    @Test
    fun `the bytes are asked for once, however often they are read`() {
        source().open(from(0))
        source().open(from(0))
        assertEquals(1, asked)
    }

    @Test
    fun `media that arrives from its beginning again takes the place of what was there`() {
        add(1, 2, 3)
        file.empty()
        val source = source()
        source.open(from(0))
        val first = waiting { source.next() }
        add(7, 8)
        assertEquals(listOf<Byte>(7, 8), first.now())
    }

    @Test
    fun `a file that breaks off plays to there and fails without another try`() {
        add(1, 2)
        val source = source()
        source.open(from(0))
        file.end(whole = false)
        assertEquals(listOf<Byte>(1, 2), source.next())
        assertThrows(FileNotFoundException::class.java) { source.next() }
    }

    @Test
    fun `a dropped file fails for whoever still reads it`() {
        add(1, 2, 3, 4, 5)
        val source = source()
        source.open(from(0))
        val opening = waiting { source(whole = true).open(from(2)) }
        file.drop()
        assertTrue(assertThrows(ExecutionException::class.java) { opening.now() }.cause is FileNotFoundException)
        assertThrows(FileNotFoundException::class.java) { source.next() }
    }

    @Test
    fun `a reader that ExoPlayer interrupts takes nothing from the others`() {
        add(1)
        val interrupted = CompletableFuture<Throwable?>()
        val reader = thread {
            val source = source()
            source.open(from(0))
            source.next()
            interrupted.complete(runCatching { source.next() }.exceptionOrNull())
        }
        while (reader.state != Thread.State.WAITING) Thread.yield()
        reader.interrupt()
        assertTrue(interrupted.now() is InterruptedIOException)
        add(2)
        val other = source()
        other.open(from(0))
        assertEquals(listOf<Byte>(1, 2), other.next())
    }

    @Test
    fun `nothing is left in the folder`() {
        add(1)
        assertArrayEquals(emptyArray<String>(), folder.root.list())
    }
}
