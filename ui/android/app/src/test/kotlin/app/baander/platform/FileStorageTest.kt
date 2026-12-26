package app.baander.platform

import app.baander.client.ServiceException
import java.io.File
import java.nio.file.Files
import java.nio.file.Path
import java.util.concurrent.atomic.AtomicBoolean
import kotlin.concurrent.thread
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Rule
import org.junit.Test
import org.junit.rules.TemporaryFolder

class FileStorageTest {
    @get:Rule
    val folder = TemporaryFolder()

    private val storage by lazy { FileStorage(folder.root) }

    private fun text(name: String) = storage.read(name)?.decodeToString()

    @Test
    fun `entries outlive the storage and are listed by the beginning of their names`() {
        storage.write("session.json", "Anna".encodeToByteArray())
        storage.write("pins/a.pin.json", "1".encodeToByteArray())
        storage.write("pins/b.pin.json", "2".encodeToByteArray())
        storage.write("session.json", "Bo".encodeToByteArray())

        val later = FileStorage(folder.root)
        assertEquals("Bo", later.read("session.json")?.decodeToString())
        assertEquals(listOf("pins/a.pin.json", "pins/b.pin.json"), later.namesBeginningWith("pins/"))
        assertEquals(listOf("pins/a.pin.json", "pins/b.pin.json", "session.json"), later.namesBeginningWith(""))

        later.remove("pins/a.pin.json")
        later.remove("pins/a.pin.json")
        assertNull(later.read("pins/a.pin.json"))
        assertEquals(listOf("pins/b.pin.json"), later.namesBeginningWith("pins/"))
    }

    @Test
    fun `at no moment of a write is there anything but the earlier or the new entry`() {
        // Whatever a reader can see is what an app would find that was ended at this moment.
        val entries = List(2) { version -> ByteArray(1_000_000) { version.toByte() } }
        storage.write("session.json", entries[0])
        val isWriting = AtomicBoolean(true)
        val writer = thread {
            repeat(100) { storage.write("session.json", entries[it % 2]) }
            isWriting.set(false)
        }
        while (isWriting.get()) {
            val seen = checkNotNull(FileStorage(folder.root).read("session.json"))
            assertArrayEquals(entries[seen.firstOrNull()?.toInt() ?: 0], seen)
        }
        writer.join()
    }

    @Test
    fun `what a cut-off write left behind is no entry and does not stop the next write`() {
        storage.write("session.json", "Anna".encodeToByteArray())
        File(folder.root, "unfinished").writeText("Bo is only ha")

        assertEquals("Anna", text("session.json"))
        assertEquals(listOf("session.json"), storage.namesBeginningWith(""))
        storage.write("session.json", "Bo".encodeToByteArray())
        assertEquals("Bo", text("session.json"))
    }

    @Test
    fun `a write that fails says so and leaves the earlier entry`() {
        storage.write("session.json", "Anna".encodeToByteArray())
        // Opens like a file and has no room for a byte.
        Files.createSymbolicLink(File(folder.root, "unfinished").toPath(), Path.of("/dev/full"))

        val failure = assertThrows(ServiceException::class.java) { storage.write("session.json", "Bo".encodeToByteArray()) }
        assertEquals("Bånder could not save what it keeps on this device: No space left on device", failure.message)
        assertEquals("Anna", text("session.json"))
    }
}
