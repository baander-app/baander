package app.baander.playback.service

import android.content.Context
import android.os.Bundle
import android.os.Process
import androidx.media3.common.Player
import androidx.media3.session.MediaSession.ControllerInfo
import androidx.test.core.app.ApplicationProvider
import org.junit.Assert.assertEquals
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

    @Test
    fun `a book has its skips and chapters among Android's buttons, and music what Android chooses`() {
        val app = ApplicationProvider.getApplicationContext<Context>()
        val commands = { music: Playback? -> app.buttonsOf(music).map { it.playerCommand } }
        val skips = listOf(Player.COMMAND_SEEK_BACK, Player.COMMAND_SEEK_FORWARD)
        assertEquals(skips + listOf(Player.COMMAND_SEEK_TO_PREVIOUS, Player.COMMAND_SEEK_TO_NEXT), commands(book()))
        assertEquals("One without chapters.", skips, commands(book().copy(canSkip = false)))
        assertEquals(emptyList<Int>(), commands(song()))
        assertEquals(emptyList<Int>(), commands(null))
    }
}
