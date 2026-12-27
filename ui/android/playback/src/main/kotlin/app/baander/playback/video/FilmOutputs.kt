package app.baander.playback.video

import android.content.Context
import android.hardware.display.DisplayManager
import android.os.Handler
import android.os.HandlerThread
import android.os.Looper
import android.view.Display
import androidx.media3.exoplayer.audio.AudioCapabilitiesReceiver
import app.baander.client.PlayableMedia

/**
 * Tells on the main thread what the device plays of films, first now and then when another screen or another receiver
 * has changed it. A screen also reports each change of its frame rate, which changes nothing here.
 */
internal class FilmOutputs(private val context: Context, private val changed: (PlayableMedia) -> Unit) : AutoCloseable {
    private val main = Handler(Looper.getMainLooper())

    /** Android takes a while to list its decoders. */
    private val thread = HandlerThread("outputs").apply { start() }
    private val worker = Handler(thread.looper)
    private val describe = Runnable {
        val now = playableVideo(context)
        main.post { tell(now) }
    }
    private var told: PlayableMedia? = null
    private var isClosed = false

    private val screens = object : DisplayManager.DisplayListener {
        override fun onDisplayAdded(displayId: Int) = follow(displayId)
        override fun onDisplayChanged(displayId: Int) = follow(displayId)
        override fun onDisplayRemoved(displayId: Int) {}

        private fun follow(displayId: Int) {
            if (displayId == Display.DEFAULT_DISPLAY) describeSoon()
        }
    }
    private val displays = context.getSystemService(DisplayManager::class.java)
    private val receiver = AudioCapabilitiesReceiver(context, { describeSoon() }, FILM_SOUND, /* routedDevice = */ null)

    init {
        displays.registerDisplayListener(screens, main)
        receiver.register()
        worker.post(describe)
    }

    /** A cable that is plugged in changes the screen and the receiver several times in a row. */
    private fun describeSoon() {
        worker.removeCallbacks(describe)
        worker.postDelayed(describe, SETTLES)
    }

    private fun tell(now: PlayableMedia) {
        if (isClosed || now == told) return
        told = now
        changed(now)
    }

    override fun close() {
        isClosed = true
        displays.unregisterDisplayListener(screens)
        receiver.unregister()
        thread.quitSafely()
    }

    private companion object {
        /** In milliseconds. */
        const val SETTLES = 500L
    }
}
