package app.baander.platform

import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.IntentFilter
import android.os.Handler
import android.os.HandlerThread
import android.os.Looper
import app.baander.client.BaanderClient
import app.baander.client.ClientServices
import app.baander.client.Household

/** A thread for a client, which is not the main one: the core waits for files and signatures. A player works on it too. */
fun clientThread() = HandlerThread("client").apply { start() }

/** A client core with the [thread] it works on. */
class RunningClient(
    private val context: Context, private val services: ClientServices, household: Household? = null, private val thread: HandlerThread = clientThread(),
) : AutoCloseable {
    val looper: Looper get() = thread.looper
    val client = BaanderClient(services, looper, household)

    private val wakeUps = object : BroadcastReceiver() {
        override fun onReceive(context: Context, intent: Intent) = client.deviceAwoke()
    }

    init {
        context.registerReceiver(wakeUps, IntentFilter(Intent.ACTION_SCREEN_ON), null, Handler(looper))
    }

    /** Waits until the client has ended, so that the next one can have its files. Not for the client's own thread. */
    override fun close() {
        context.unregisterReceiver(wakeUps)
        client.close()
        (services.player as? AutoCloseable)?.close()
        // The end of the client and that of its player are waiting on the looper, which still does what is due.
        thread.quitSafely()
        thread.join()
    }
}
