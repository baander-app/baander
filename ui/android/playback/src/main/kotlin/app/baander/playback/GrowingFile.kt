package app.baander.playback

import android.net.Uri
import androidx.media3.common.C
import androidx.media3.common.PlaybackException
import androidx.media3.datasource.DataSource
import androidx.media3.datasource.DataSourceException
import androidx.media3.datasource.DataSpec
import androidx.media3.datasource.TransferListener
import java.io.File
import java.io.FileNotFoundException
import java.io.IOException
import java.io.InterruptedIOException
import java.io.RandomAccessFile
import java.nio.ByteBuffer
import java.util.concurrent.atomic.AtomicBoolean
import java.util.concurrent.locks.ReentrantLock
import kotlin.concurrent.withLock

/** A song that the server converts while it plays. The client's thread adds to it, and ExoPlayer's loading threads read. */
internal class GrowingFile(private val folder: File) {
    private val lock = ReentrantLock()
    private val changed = lock.newCondition()
    private var file: RandomAccessFile? = null
    private var received = 0L
    private var isWhole = false
    private var isBroken = false
    private val isWanted = AtomicBoolean()

    /** True for the first one that asks. */
    fun want(): Boolean = !isWanted.getAndSet(true)

    fun add(bytes: ByteBuffer) = change {
        val channel = (file ?: create().also { file = it }).channel
        while (bytes.hasRemaining()) received += channel.write(bytes, received)
    }

    /** Without a name it is gone when the app is, and nothing that cleans the cache can take it from the player. */
    private fun create(): RandomAccessFile {
        val named = File.createTempFile("song", null, folder)
        return RandomAccessFile(named, "rw").also { named.delete() }
    }

    fun empty() = change { received = 0 }

    fun end(whole: Boolean) = change { if (whole) isWhole = true else isBroken = true }

    fun drop() = change {
        received = 0
        isWhole = false
        isBroken = true
        file?.close()
    }

    private inline fun change(change: () -> Unit) = lock.withLock {
        change()
        changed.signalAll()
    }

    /** Null until the file is whole. */
    val length: Long? get() = lock.withLock { received.takeIf { isWhole } }

    fun awaitLength(): Long = lock.withLock {
        awaitUnless { isWhole }
        received
    }

    /** Waits for bytes behind this position. Returns how many it read, or [C.RESULT_END_OF_INPUT]. */
    fun read(position: Long, target: ByteArray, offset: Int, length: Int): Int = lock.withLock {
        awaitUnless { received > position || isWhole }
        if (received <= position) return C.RESULT_END_OF_INPUT
        // A channel would close for everybody when ExoPlayer interrupts one of its loading threads.
        checkNotNull(file).run {
            seek(position)
            read(target, offset, minOf(length.toLong(), received - position).toInt())
        }
    }

    private inline fun awaitUnless(isThere: () -> Boolean) {
        while (!isThere()) {
            // ExoPlayer does not try again after this kind of failure. The core knows why, and what comes next.
            if (isBroken) throw FileNotFoundException("The converted song did not arrive.")
            try {
                changed.await()
            } catch (_: InterruptedException) {
                throw InterruptedIOException()
            }
        }
    }
}

/**
 * Reads the file while it grows. ExoPlayer cannot jump in an Ogg file of unknown length, so one that is to begin or go
 * on elsewhere than at its start is [whole] before it opens.
 */
internal class GrowingFileSource(private val file: GrowingFile, private val whole: Boolean, private val ask: () -> Unit) : DataSource {
    private var spec: DataSpec? = null
    private var position = 0L

    override fun open(dataSpec: DataSpec): Long {
        spec = dataSpec
        position = dataSpec.position
        if (file.want()) ask()
        val length = if (whole) file.awaitLength() else file.length
        return when {
            length == null -> C.LENGTH_UNSET.toLong()
            length >= position -> length - position
            else -> throw DataSourceException(PlaybackException.ERROR_CODE_IO_READ_POSITION_OUT_OF_RANGE)
        }
    }

    @Throws(IOException::class)
    override fun read(buffer: ByteArray, offset: Int, length: Int): Int {
        if (length == 0) return 0
        return file.read(position, buffer, offset, length).also { if (it > 0) position += it }
    }

    override fun getUri(): Uri? = spec?.uri

    override fun close() {
        spec = null
    }

    /** Only the network's speed is of interest to them. */
    override fun addTransferListener(transferListener: TransferListener) {}
}
