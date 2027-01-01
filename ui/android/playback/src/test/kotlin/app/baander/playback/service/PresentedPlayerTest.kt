package app.baander.playback.service

import android.app.Activity
import android.media.AudioManager
import androidx.media3.common.C
import androidx.media3.common.MediaMetadata
import androidx.media3.common.Player
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.cancel
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.annotation.Config

@RunWith(AndroidJUnit4::class)
@Config(application = TestApplication::class)
class PresentedPlayerTest {
    private val app = ApplicationProvider.getApplicationContext<TestApplication>()
    private val core = app.core
    private val scope = CoroutineScope(Dispatchers.Main.immediate)
    private val player by lazy { PresentedPlayer(app, app.playback, scope) }

    @After
    fun end() {
        scope.cancel()
        app.playback.close()
    }

    private fun open(music: Playback) {
        app.playback
        Robolectric.buildActivity(Activity::class.java).setup()
        core.playback.value = music
        player
        pass()
    }

    private fun queue(vararg ids: String, index: Int = 0) = Queue(ids.map { Queue.Track(it, "The $it", "Anna Sørensen") }, index)
    private val titles get() = List(player.mediaItemCount) { "${player.getMediaItemAt(it).mediaMetadata.title}" }
    private val state get() = player.playWhenReady to player.playbackState

    @Test
    fun `it shows the music and whether it plays, waits or is paused`() {
        open(song())
        assertEquals(true to Player.STATE_READY, state)
        assertEquals("The song-1", player.mediaMetadata.title)
        assertEquals("Anna Sørensen", player.mediaMetadata.artist)
        assertEquals("/api/albums/gold/cover", "${player.mediaMetadata.artworkUri}")
        assertEquals(200_000, player.duration)
        core.playback.value = song().copy(reconnecting = true)
        pass()
        assertEquals(true to Player.STATE_BUFFERING, state)
        core.playback.value = song(playing = false)
        pass()
        assertEquals(false to Player.STATE_READY, state)
        core.playback.value = Playback()
        pass()
        assertEquals(false to Player.STATE_IDLE, state)
        assertEquals(0, player.mediaItemCount)
    }

    @Test
    fun `during a call it goes on wanting to play`() {
        open(song())
        app.report(AudioManager.AUDIOFOCUS_LOSS_TRANSIENT)
        assertEquals(true to Player.STATE_BUFFERING, state)
    }

    @Test
    fun `the queue stands around the current song`() {
        open(song("b"))
        assertEquals("The queue has another song.", listOf("The b"), titles)
        core.queue.value = queue("a", "b", "c", "a", index = 1)
        pass()
        assertEquals(listOf("The a", "The b", "The c", "The a"), titles)
        assertEquals(1, player.currentMediaItemIndex)
        player.seekTo(3, 0)
        assertEquals("queue.playAt index=3", core.last("queue"))
    }

    @Test
    fun `of a long queue it shows a part and still plays the right song`() {
        val ids = List(1000) { "$it" }
        open(song("500"))
        core.queue.value = queue(*ids.toTypedArray(), index = 500)
        pass()
        assertTrue("${player.mediaItemCount}", player.mediaItemCount in 50..150)
        assertEquals("The 500", player.mediaMetadata.title)
        val index = player.currentMediaItemIndex + 3
        assertEquals("The 503", player.getMediaItemAt(index).mediaMetadata.title)
        player.seekTo(index, 0)
        assertEquals("queue.playAt index=503", core.last("queue"))
    }

    @Test
    fun `next and previous are the core's, also at the end of what is shown`() {
        open(song())
        player.seekToNext()
        assertEquals("playback.next", core.last("playback"))
        player.seekToPrevious()
        assertEquals("playback.previous", core.last("playback"))
        core.playback.value = song().copy(canSkip = false, canSeek = false)
        pass(1.0)
        assertFalse(player.isCommandAvailable(Player.COMMAND_SEEK_TO_NEXT))
        assertFalse(player.isCommandAvailable(Player.COMMAND_SEEK_IN_CURRENT_MEDIA_ITEM))
    }

    @Test
    fun `the position counts on by itself and follows a jump`() {
        open(song().copy(position = 50.0))
        assertEquals(50_000.0, player.currentPosition.toDouble(), 100.0)
        pass(10.0)
        assertEquals(60_000.0, player.currentPosition.toDouble(), 100.0)
        core.moveTo(120.0)
        pass()
        assertEquals(120_000.0, player.currentPosition.toDouble(), 100.0)
        core.playback.value = song(playing = false)
        pass(10.0)
        assertEquals(120_000.0, player.currentPosition.toDouble(), 100.0)
    }

    @Test
    fun `the next song begins at its start`() {
        open(song().copy(position = 199.0))
        pass(1.0)
        core.playback.value = song("song-2").copy(position = 0.1)
        pass(5.0)
        assertEquals("The song-2", player.mediaMetadata.title)
        assertEquals(5_000.0, player.currentPosition.toDouble(), 200.0)
    }

    @Test
    fun `music that comes from another device begins where it stood there`() {
        open(song())
        pass(10.0)
        core.playback.value = song("song-2").copy(position = 83.0)
        pass()
        assertEquals(83_000.0, player.currentPosition.toDouble(), 100.0)
    }

    @Test
    fun `a jump reaches the core and is shown at once`() {
        open(song())
        player.seekTo(30_000)
        assertEquals("playback.seekControls position=30.0", core.last("playback"))
        assertEquals(30_000.0, player.currentPosition.toDouble(), 100.0)
    }

    @Test
    fun `a station is live`() {
        core.queue.value = queue("a", "b")
        open(Playback(kind = "station", id = "radio:p3", title = "P3", subtitle = "Denmark", live = true, playing = true))
        assertTrue(player.isCurrentMediaItemLive)
        assertEquals(listOf("P3"), titles)
        assertFalse(player.isCommandAvailable(Player.COMMAND_SEEK_TO_NEXT))
    }

    @Test
    fun `without chapters a book goes back to its beginning, and nothing follows it`() {
        open(book().copy(canSkip = false))
        player.seekToPrevious()
        assertEquals("playback.previous", core.last("playback"))
        assertFalse(player.isCommandAvailable(Player.COMMAND_SEEK_TO_NEXT))
        assertFalse(player.isCommandAvailable(Player.COMMAND_SEEK_TO_MEDIA_ITEM))
        core.playback.value = song().copy(canSkip = false)
        pass(1.0)
        assertFalse(player.isCommandAvailable(Player.COMMAND_SEEK_TO_PREVIOUS))
    }

    @Test
    fun `of a book it shows the chapter that plays, in the book`() {
        core.queue.value = queue("a", "b")
        open(book())
        assertEquals("The queue waits meanwhile.", listOf("Low Tide"), titles)
        assertEquals("The Lamp on Hollow Point", player.mediaMetadata.albumTitle)
        assertEquals("Ellen Winther", player.mediaMetadata.artist)
        assertEquals(MediaMetadata.MEDIA_TYPE_AUDIO_BOOK_CHAPTER, player.mediaMetadata.mediaType)
        assertEquals(1_200_000, player.duration)
        core.playback.value = book().copy(id = "book-1", title = "The Lamp on Hollow Point", chapter = "", album = "")
        pass()
        assertEquals(MediaMetadata.MEDIA_TYPE_AUDIO_BOOK, player.mediaMetadata.mediaType)
    }

    @Test
    fun `an episode of a podcast is one, with its chapters and without`() {
        open(book().copy(episode = true))
        assertEquals("Low Tide", player.mediaMetadata.title)
        assertEquals(MediaMetadata.MEDIA_TYPE_PODCAST_EPISODE, player.mediaMetadata.mediaType)
        core.playback.value = book().copy(episode = true, id = "episode-1", chapter = "", album = "")
        pass()
        assertEquals(MediaMetadata.MEDIA_TYPE_PODCAST_EPISODE, player.mediaMetadata.mediaType)
    }

    @Test
    fun `the position in a chapter counts on at the speed of the book`() {
        open(book())
        assertEquals(1.5f, player.playbackParameters.speed)
        pass(10.0)
        assertEquals(115_000.0, player.currentPosition.toDouble(), 100.0)
        core.queue.value = queue("a")
        pass()
        assertEquals("Other news leaves it where it is.", 115_000.0, player.currentPosition.toDouble(), 100.0)
        core.pausesAt = 115.2
        app.report(AudioManager.AUDIOFOCUS_LOSS_TRANSIENT)
        pass(10.0)
        assertEquals("A call holds it.", 115_200.0, player.currentPosition.toDouble(), 100.0)
    }

    @Test
    fun `while the server prepares a book it waits at its place`() {
        open(book().copy(preparing = true))
        assertEquals(true to Player.STATE_BUFFERING, state)
        pass(60.0)
        assertEquals(100_000, player.currentPosition)
    }

    @Test
    fun `an episode whose file the server gets says how far that is, and why it does not come`() {
        open(song())
        core.showGetting(40)
        pass()
        assertEquals(true to Player.STATE_BUFFERING, state)
        assertEquals(listOf("Ropes"), titles)
        assertEquals("Getting the episode… 40 %", player.mediaMetadata.artist)
        assertEquals("Harbour Talk", player.mediaMetadata.albumTitle)
        assertEquals(MediaMetadata.MEDIA_TYPE_PODCAST_EPISODE, player.mediaMetadata.mediaType)
        assertEquals(C.TIME_UNSET, player.duration)
        for (command in listOf(Player.COMMAND_SEEK_BACK, Player.COMMAND_SEEK_FORWARD, Player.COMMAND_SEEK_TO_PREVIOUS, Player.COMMAND_SEEK_IN_CURRENT_MEDIA_ITEM)) {
            assertFalse("$command", player.isCommandAvailable(command))
        }
        assertEquals(emptyList<Any>(), app.buttonsOf(core.playback.value))
        core.showGetting(73)
        pass(1.0)
        assertEquals("Getting the episode… 73 %", player.mediaMetadata.artist)

        core.showGetting(failure = "The publisher's server did not answer.")
        pass()
        assertEquals(false to Player.STATE_READY, state)
        assertEquals("The publisher's server did not answer.", player.mediaMetadata.artist)
        player.play()
        pass()
        assertEquals("It asks for the file again.", "playback.play", core.last("playback"))

        core.getting.value = null
        core.playback.value = book().copy(episode = true, id = "ropes", title = "Ropes", subtitle = "Harbour Talk", chapter = "", album = "")
        pass()
        assertEquals("Harbour Talk", player.mediaMetadata.artist)
        assertTrue(player.isCommandAvailable(Player.COMMAND_SEEK_FORWARD))
        assertEquals(2, app.buttonsOf(core.playback.value.copy(canSkip = false)).size)
    }

    @Test
    fun `the end of the controls ends the wait for a file`() {
        open(song())
        core.showGetting()
        pass()
        player.stop()
        pass()
        assertEquals(listOf("playback.pause", "spoken.stopGetting"), core.told.takeLast(2))
        core.getting.value = null
        core.playback.value = song(playing = false)
        pass()
        assertEquals("What played before is put away too.", 0, player.mediaItemCount)
    }

    @Test
    fun `the end of the controls of a book ends no wait`() {
        open(book())
        player.stop()
        pass()
        assertEquals("playback.pause", core.last("playback", "spoken"))
    }

    @Test
    fun `the skips, the chapters and the speed of a book are the core's`() {
        open(book(position = 5.0))
        player.seekBack()
        assertEquals("It leads into the chapter before.", "spoken.skipBack", core.last("spoken", "playback"))
        player.seekForward()
        assertEquals("spoken.skipForward", core.last("spoken", "playback"))
        player.seekToNext()
        assertEquals("playback.next", core.last("spoken", "playback"))
        player.seekTo(600_000)
        assertEquals("playback.seekControls position=600.0", core.last("spoken", "playback"))
        player.setPlaybackSpeed(1.25f)
        assertEquals("spoken.setRate rate=1.25", core.last("spoken", "playback"))
    }

    @Test
    fun `music has no skips and no speed`() {
        open(song())
        for (command in listOf(Player.COMMAND_SEEK_BACK, Player.COMMAND_SEEK_FORWARD, Player.COMMAND_SET_SPEED_AND_PITCH)) {
            assertFalse("$command", player.isCommandAvailable(command))
        }
    }

    @Test
    fun `pause and play reach the core`() {
        open(song())
        player.pause()
        pass()
        assertFalse(core.playback.value.playing)
        player.play()
        pass()
        assertTrue(core.playback.value.playing)
    }

    @Test
    fun `it says what goes on while there is no music yet`() {
        app.playback.play()
        player
        assertEquals(listOf("Starting…"), titles)
        assertEquals(true to Player.STATE_BUFFERING, state)
    }
}
