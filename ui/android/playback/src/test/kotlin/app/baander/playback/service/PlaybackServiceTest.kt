package app.baander.playback.service

import android.os.Bundle
import android.os.Process
import androidx.media3.session.MediaSession.ControllerInfo
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

@RunWith(RobolectricTestRunner::class)
class PlaybackServiceTest {
    private fun controller(uid: Int, isTrusted: Boolean): ControllerInfo =
        ControllerInfo.createTestOnlyControllerInfo("app.somebody", 1, uid, 1, 1, isTrusted, Bundle.EMPTY, true)

    @Test
    fun `only the app itself and what Android trusts may control the music`() {
        assertTrue(mayControl(controller(uid = 1000, isTrusted = true)))
        assertTrue(mayControl(controller(Process.myUid(), isTrusted = false)))
        assertFalse(mayControl(controller(Process.myUid() + 1, isTrusted = false)))
    }
}
