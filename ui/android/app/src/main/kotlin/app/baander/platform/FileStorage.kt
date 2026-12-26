package app.baander.platform

import app.baander.client.PrivateStorage
import app.baander.client.ServiceException
import java.io.File
import java.io.FileOutputStream
import java.io.IOException
import java.nio.file.Files
import java.nio.file.StandardCopyOption.ATOMIC_MOVE

/**
 * Keeps each entry in a file of its own. A new one is written beside the entries and then renamed into its place,
 * which the file system does whole or not at all.
 */
class FileStorage(root: File) : PrivateStorage {
    private val entries = File(root, "entries")
    private val unfinished = File(root, "unfinished")

    override fun read(name: String): ByteArray? = attempt("read") {
        File(entries, name).takeIf(File::exists)?.readBytes()
    }

    override fun write(name: String, bytes: ByteArray) = attempt("save") {
        val entry = File(entries, name)
        Files.createDirectories(entry.toPath().parent)
        FileOutputStream(unfinished).use {
            it.write(bytes)
            // Without it the rename can reach the disk before the bytes do.
            it.fd.sync()
        }
        Files.move(unfinished.toPath(), entry.toPath(), ATOMIC_MOVE)
        Unit
    }

    override fun remove(name: String) = attempt("remove") {
        Files.deleteIfExists(File(entries, name).toPath())
        Unit
    }

    override fun namesBeginningWith(prefix: String): List<String> =
        entries.walk().filter(File::isFile).map { it.relativeTo(entries).path }.filter { it.startsWith(prefix) }.sorted().toList()

    private fun <Result> attempt(what: String, work: () -> Result): Result = try {
        work()
    } catch (failure: IOException) {
        throw ServiceException("Bånder could not $what what it keeps on this device: ${failure.message}", failure)
    }
}
