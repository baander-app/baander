package app.baander.playback.video

import android.os.Handler
import android.view.Surface
import androidx.media3.common.text.Cue
import java.util.concurrent.CountDownLatch
import java.util.concurrent.TimeUnit
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.asStateFlow

/** What a page shows of the film that plays. [FilmPicture] draws it. */
class Film internal constructor(private val client: Handler) {
    /** The width of the picture for each part of its height, null before the first film. */
    val shape: StateFlow<Float?> get() = mutableShape.asStateFlow()

    internal val mutableShape = MutableStateFlow<Float?>(null)

    /** Something of the film that is open has been drawn, so the surface no longer holds the one before it. */
    internal val isDrawn = MutableStateFlow(false)
    internal val cues = MutableStateFlow(emptyList<Cue>())

    /** The surface of the page that appeared last. The main thread writes it, and the client's thread reads it. */
    @Volatile
    internal var surface: Surface? = null
        private set

    /** On the client's thread. */
    internal var onSurfaceChange: () -> Unit = {}

    /** For the main thread, as the next one. */
    internal fun appears(surface: Surface) {
        this.surface = surface
        client.post { onSurfaceChange() }
    }

    /**
     * Android takes the surface away when this returns, and a decoder that still draws on it fails. The main thread does
     * not wait longer than ExoPlayer itself does, because a page that hangs is worse.
     */
    internal fun disappears(surface: Surface) {
        if (this.surface === surface) this.surface = null
        val isGone = CountDownLatch(1)
        val isAsked = client.postAtFrontOfQueue {
            onSurfaceChange()
            isGone.countDown()
        }
        if (isAsked) isGone.await(LONGEST_WAIT_MILLIS, TimeUnit.MILLISECONDS)
    }

    private companion object {
        const val LONGEST_WAIT_MILLIS = 2000L
    }
}
