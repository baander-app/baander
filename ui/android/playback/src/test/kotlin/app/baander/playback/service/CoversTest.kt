package app.baander.playback.service

import android.app.Application
import android.net.Uri
import androidx.media3.session.MediaSession
import androidx.test.core.app.ApplicationProvider
import java.util.concurrent.ExecutionException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

@RunWith(RobolectricTestRunner::class)
class CoversTest {
    @Test
    fun `a cover is asked for as large as Android shows it, and not as the original`() {
        val app = ApplicationProvider.getApplicationContext<Application>()
        val asked = mutableListOf<Pair<String, Int>>()
        val covers = Covers(app, CoroutineScope(Dispatchers.Unconfined)) { address, pixels ->
            asked += address to pixels
            error("There is no picture.")
        }
        assertThrows(ExecutionException::class.java) { covers.loadBitmap(Uri.parse("/api/albums/gold/cover")).get() }
        assertEquals(listOf("/api/albums/gold/cover" to MediaSession.getBitmapDimensionLimit(app)), asked)
    }
}
