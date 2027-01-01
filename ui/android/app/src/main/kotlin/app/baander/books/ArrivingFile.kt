package app.baander.books

import app.baander.client.FileReceiver
import java.io.IOException
import java.io.InputStream
import java.nio.ByteBuffer
import java.util.concurrent.locks.ReentrantLock
import kotlin.concurrent.withLock
import kotlin.time.Duration
import kotlin.time.Duration.Companion.milliseconds

/**
 * A file of a book that the browser view reads while it arrives. No more of a picture waits here than [ROOM], so the server
 * gets no further ahead, and a book of large pictures needs no memory for them.
 *
 * A text [is read whole][isText] or not at all. The browser view would show the half of a section as if it were all of it, and
 * after an error it says nothing for a long time. A section without anything in it is one that the engine offers to load again.
 *
 * Whoever reads waits for bytes as long as the [patience] lasts, which is asked for before each wait. While the file [lingers],
 * its end is not told.
 */
internal class ArrivingFile(
    private val isText: Boolean, private val patience: (ArrivingFile) -> Duration = { Duration.INFINITE }, private val lingers: (ArrivingFile) -> Boolean = { false },
) : InputStream(), FileReceiver {
    private val lock = ReentrantLock()
    private val changed = lock.newCondition()

    // Behind the lock
    private val parts = ArrayDeque<ByteBuffer>()

    /** The bytes that have come and that nobody has read. */
    var waiting = 0
        private set
    private var isOver = false
    private var hasFailed = false
    private var isClosed = false
    private var onClose = {}

    /** The next bytes, on the thread of the network, which waits here for the browser view. */
    override fun take(bytes: ByteBuffer) = lock.withLock {
        while (!isClosed && !isOver && !isText && waiting >= ROOM) changed.awaitUninterruptibly()
        if (isClosed || isOver) throw IOException("Nobody reads the file any more.")
        parts += bytes
        waiting += bytes.remaining()
        changed.signalAll()
    }

    /**
     * Nothing more comes, because all of it is here or because it [has failed][hasFailed]. While [leave] runs nobody asks for
     * patience, and after it nobody does any more.
     */
    fun end(hasFailed: Boolean, leave: () -> Unit = {}) = lock.withLock {
        leave()
        isOver = true
        this.hasFailed = hasFailed
        changed.signalAll()
    }

    /** Runs once the browser view is done with the file, whether it has read all of it or not. */
    fun onClose(work: () -> Unit) {
        if (lock.withLock { onClose = work; isClosed }) work()
    }

    override fun read(): Int = ByteArray(1).let { if (read(it, 0, 1) < 0) -1 else it[0].toInt() and 0xFF }

    override fun read(buffer: ByteArray, offset: Int, length: Int): Int = lock.withLock {
        if (length == 0) return 0
        while (!isClosed && !isOver && (isText || parts.isEmpty())) {
            val patience = patience(this)
            if (patience <= Duration.ZERO) throw IOException("The file of the book has to wait.")
            changed.awaitNanos(minOf(patience, LOOK_AGAIN).inWholeNanoseconds)
        }
        while (!isClosed && parts.isEmpty() && lingers(this)) changed.awaitNanos(LINGER.inWholeNanoseconds)
        if (isClosed || isText && hasFailed) return -1
        val part = parts.firstOrNull() ?: if (hasFailed) throw IOException("The file of the book did not come whole.") else return -1
        val count = minOf(length, part.remaining())
        part.get(buffer, offset, count)
        if (!part.hasRemaining()) parts.removeFirst()
        waiting -= count
        changed.signalAll()
        count
    }

    override fun close() {
        val work = lock.withLock {
            isClosed = true
            parts.clear()
            changed.signalAll()
            onClose
        }
        work()
    }

    private companion object {
        const val ROOM = 256 * 1024
        val LOOK_AGAIN = 100.milliseconds
        val LINGER = 20.milliseconds
    }
}
