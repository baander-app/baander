package app.baander.client

import android.os.Handler
import android.os.Looper

/** The one thread of a client. */
internal interface CoreThread {
    val isCurrent: Boolean

    /** False once the thread has ended, and then nothing carries out the task. */
    fun post(task: () -> Unit): Boolean

    /** Runs the task once after this time, which does not pass while the device sleeps. It replaces the one before. */
    fun wakeUpAfter(millis: Long, task: () -> Unit)
    fun cancelWakeUp()
}

internal class LooperThread(looper: Looper) : CoreThread {
    private val handler = Handler(looper)
    private var wakeUp: Runnable? = null

    override val isCurrent: Boolean get() = handler.looper.isCurrentThread

    override fun post(task: () -> Unit): Boolean = handler.post(task)

    override fun wakeUpAfter(millis: Long, task: () -> Unit) {
        cancelWakeUp()
        wakeUp = Runnable(task).also { handler.postDelayed(it, millis) }
    }

    override fun cancelWakeUp() {
        wakeUp?.let(handler::removeCallbacks)
        wakeUp = null
    }
}
