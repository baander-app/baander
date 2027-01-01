package app.baander.playback.service

import android.app.Activity
import android.content.Intent
import android.content.res.Configuration
import android.media.AudioAttributes
import android.media.AudioManager
import android.net.ConnectivityManager
import android.net.NetworkCapabilities
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.async
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.flow
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertSame
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.shadows.ShadowNetworkCapabilities
import org.robolectric.shadows.ShadowPowerManager

@RunWith(AndroidJUnit4::class)
@Config(application = TestApplication::class)
class PlaybackKeeperTest {
    private val app = ApplicationProvider.getApplicationContext<TestApplication>()
    private val core = app.core
    private val audio = shadowOf(app.getSystemService(AudioManager::class.java))
    private val keeper by lazy { app.playback }
    private var page = Robolectric.buildActivity(Activity::class.java)

    /** The app is open and has music. */
    private fun open(music: Playback = song(playing = false)) {
        keeper
        page.setup()
        core.playback.value = music
        pass()
    }

    private fun play() {
        core.playback.value = core.playback.value.copy(playing = true)
        pass()
    }

    private fun hide() {
        page.pause().stop()
        pass()
    }

    private fun focus(change: Int) = app.report(change)

    private fun unplugHeadphones() {
        app.sendBroadcast(Intent(AudioManager.ACTION_AUDIO_BECOMING_NOISY))
        pass()
    }

    private val shown get() = keeper.shown.value.copy(toldAt = 0)
    private val isAwake get() = ShadowPowerManager.getLatestWakeLock()?.isHeld == true
    private val hasFocus get() = audio.lastAudioFocusRequest != null && audio.lastAbandonedAudioFocusRequest == null
    private val hasService get() = shadowOf(app).boundServiceConnections.isNotEmpty()
    private val isConnected get() = core.last("live.pause", "live.resume") != "live.pause"

    @After
    fun end() = app.playback.close()

    // The sound of others

    @Test
    fun `music returns after a call`() {
        open()
        play()
        focus(AudioManager.AUDIOFOCUS_LOSS_TRANSIENT)
        assertFalse(core.playback.value.playing)
        assertEquals(Shown(core.playback.value, wants = true, waits = true), shown)
        hide()
        pass(3600.0)
        assertTrue("The service stays in the foreground and the app reachable.", hasService && isConnected)

        focus(AudioManager.AUDIOFOCUS_GAIN)
        assertTrue(core.playback.value.playing)
        assertEquals(Shown(core.playback.value, wants = true, waits = false), shown)
    }

    @Test
    fun `music that is started during a call begins after it`() {
        open()
        audio.setNextFocusRequestResponse(AudioManager.AUDIOFOCUS_REQUEST_DELAYED)
        play()
        assertFalse(core.playback.value.playing)
        audio.setNextFocusRequestResponse(AudioManager.AUDIOFOCUS_REQUEST_GRANTED)
        focus(AudioManager.AUDIOFOCUS_GAIN)
        assertTrue(core.playback.value.playing)
    }

    @Test
    fun `music that Android refuses to let be heard stays paused`() {
        open()
        audio.setNextFocusRequestResponse(AudioManager.AUDIOFOCUS_REQUEST_FAILED)
        play()
        assertFalse(core.playback.value.playing)
        assertFalse(keeper.shown.value.wants)
    }

    @Test
    fun `another app that begins to play ends it for good`() {
        open()
        play()
        focus(AudioManager.AUDIOFOCUS_LOSS)
        assertFalse(core.playback.value.playing)
        focus(AudioManager.AUDIOFOCUS_GAIN)
        assertFalse(core.playback.value.playing)
    }

    private companion object {
        const val UNANSWERED = "The server did not answer the check of previous local playback."
    }

    private val asked get() = checkNotNull(audio.lastAudioFocusRequest?.audioFocusRequest)

    @Test
    fun `a direction pauses a book until it is spoken, and leaves music to Android`() {
        open(book(playing = false))
        play()
        assertEquals(AudioAttributes.CONTENT_TYPE_SPEECH, asked.audioAttributes.contentType)
        assertTrue(asked.willPauseWhenDucked())
        focus(AudioManager.AUDIOFOCUS_LOSS_TRANSIENT_CAN_DUCK)
        assertFalse(core.playback.value.playing)
        assertTrue(shown.wants)
        focus(AudioManager.AUDIOFOCUS_GAIN)
        assertTrue(core.playback.value.playing)

        core.playback.value = song()
        pass()
        assertEquals(AudioAttributes.CONTENT_TYPE_MUSIC, asked.audioAttributes.contentType)
        assertFalse(asked.willPauseWhenDucked())
        focus(AudioManager.AUDIOFOCUS_LOSS_TRANSIENT_CAN_DUCK)
        assertTrue(core.playback.value.playing)
    }

    @Test
    fun `a book that takes the place of a song asks anew, and the next song does not`() {
        open()
        play()
        val first = asked
        core.playback.value = song("song-2")
        pass()
        assertSame(first, asked)
        core.playback.value = book()
        pass()
        assertEquals(AudioAttributes.CONTENT_TYPE_SPEECH, asked.audioAttributes.contentType)
        keeper.pause()
        pass()
        assertSame("It gives back what it has.", asked, audio.lastAbandonedAudioFocusRequest)
    }

    @Test
    fun `unplugged headphones pause for good`() {
        open()
        play()
        unplugHeadphones()
        assertFalse(core.playback.value.playing)
        focus(AudioManager.AUDIOFOCUS_GAIN)
        assertFalse(core.playback.value.playing)
        assertFalse(isAwake || hasFocus || hasService)
    }

    @Test
    fun `headphones that are unplugged during a call leave the loudspeaker silent after it`() {
        open()
        play()
        focus(AudioManager.AUDIOFOCUS_LOSS_TRANSIENT)
        unplugHeadphones()
        focus(AudioManager.AUDIOFOCUS_GAIN)
        assertFalse(core.playback.value.playing)
        assertFalse(keeper.shown.value.wants)
    }

    @Test
    fun `headphones that are unplugged during an outage pause the music that waits`() {
        open()
        core.playback.value = song().copy(waiting = true, reconnecting = true)
        pass()
        assertTrue(isAwake)
        unplugHeadphones()
        assertEquals("playback.pause", core.last("playback"))
        assertFalse(isAwake)
    }

    @Test
    fun `a pause by the person during a call is one for good`() {
        open()
        play()
        focus(AudioManager.AUDIOFOCUS_LOSS_TRANSIENT)
        keeper.pause()
        focus(AudioManager.AUDIOFOCUS_GAIN)
        assertFalse(core.playback.value.playing)
    }

    @Test
    fun `what another device plays is none of its business`() {
        open(song().copy(remote = true))
        assertNull(audio.lastAudioFocusRequest)
        assertFalse(isAwake || hasService)
        unplugHeadphones()
        assertEquals(0, core.count("playback"))
        hide()
        pass(2.0)
        assertFalse(isConnected)
    }

    // The connection

    @Test
    fun `the connection closes when the app is hidden and nothing plays`() {
        open()
        assertTrue(isConnected)
        hide()
        pass(2.0)
        assertFalse(isConnected)
        assertFalse(isAwake)
        page.start().resume()
        pass()
        assertTrue(isConnected)
    }

    @Test
    fun `the connection stays while music plays or waits in a hidden app`() {
        open()
        play()
        hide()
        pass(3600.0)
        core.playback.value = song().copy(waiting = true, reconnecting = true)
        pass(600.0)
        assertTrue(isConnected && isAwake && hasService)
        core.playback.value = song(playing = false)
        pass(2.0)
        assertFalse(isConnected || isAwake || hasService)
    }

    @Test
    fun `a move keeps a hidden app connected for three minutes at most`() {
        open(Playback())
        core.devices.value = Devices(connected = true, transfer = "preparing")
        pass(300.0)
        assertFalse("The app is visible.", hasService)
        hide()
        pass(170.0)
        assertTrue(isConnected && isAwake && hasService)
        assertEquals(Shown(reason = Shown.Reason.MOVES, wants = true, waits = true), keeper.shown.value)
        pass(12.0)
        assertFalse(isConnected || isAwake || hasService)
    }

    @Test
    fun `a move that has ended lets go of the connection`() {
        open(Playback())
        core.devices.value = Devices(connected = true, busy = true)
        hide()
        pass(10.0)
        core.devices.value = Devices(connected = true)
        pass(2.0)
        assertFalse(isConnected || hasService)
    }

    @Test
    fun `one page after another and a turned screen leave the app visible`() {
        open()
        play()
        core.told.clear()
        val next = Robolectric.buildActivity(Activity::class.java).setup()
        page.pause().stop()
        pass()
        next.configurationChange(Configuration(app.resources.configuration).apply { orientation = Configuration.ORIENTATION_LANDSCAPE })
        pass()
        assertEquals(emptyList<String>(), core.told)
    }

    @Test
    fun `a hidden app shows no picture`() {
        open()
        play()
        hide()
        assertEquals("live.picture shown=false", core.last("live.picture"))
        page.start()
        pass()
        assertEquals("live.picture shown=true", core.last("live.picture"))
    }

    @Test
    fun `a film pauses when the app is left, and has no controls`() {
        open(song().copy(kind = "video"))
        assertTrue(isAwake)
        assertFalse(hasService)
        assertTrue(keeper.shown.value.isNothing)
        hide()
        assertFalse(core.playback.value.playing)
        focus(AudioManager.AUDIOFOCUS_GAIN)
        assertFalse(core.playback.value.playing)
    }

    // What the connection costs

    private val connectivity = app.getSystemService(ConnectivityManager::class.java)
    private fun capabilities(vararg which: Int): NetworkCapabilities =
        ShadowNetworkCapabilities.newInstance().also { made -> which.forEach { shadowOf(made).addCapability(it) } }

    private fun report(change: ConnectivityManager.NetworkCallback.() -> Unit) {
        shadowOf(connectivity).networkCallbacks.forEach(change)
        pass()
    }

    @Test
    fun `the core hears of the connection at the start and of each change once`() {
        val wifi = checkNotNull(connectivity.activeNetwork)
        val free = capabilities(NetworkCapabilities.NET_CAPABILITY_NOT_METERED)
        val costly = capabilities()
        shadowOf(connectivity).setNetworkCapabilities(wifi, free)
        open()
        val news = { core.told.filter { it.startsWith("network") } }
        assertEquals(listOf("network.changed metered=false"), news())
        report { onCapabilitiesChanged(wifi, free) }
        assertEquals(1, news().size)
        report { onCapabilitiesChanged(wifi, costly) }
        assertEquals("network.changed metered=true", news().last())

        val mobile = org.robolectric.shadows.ShadowNetwork.newInstance(7)
        report { onCapabilitiesChanged(mobile, costly) }
        assertEquals(3, news().size)
        report {
            onLost(mobile)
            onCapabilitiesChanged(mobile, costly)
        }
        assertEquals(4, news().size)
    }

    // A play from outside the app

    @Test
    fun `a play button after a restart waits for the place where the music stood`() {
        core.devices.value = Devices(recovery = "Checking previous local playback…")
        core.playback.value = song(playing = false)
        keeper
        pass(2.0)
        assertFalse(isConnected)
        keeper.play()
        assertEquals(Shown(core.playback.value, wants = true, waits = true), shown)
        assertTrue("It opens the connection first.", isConnected)
        keeper.cameToForeground()
        core.devices.value = Devices(connected = true, recovery = "Previous local playback stopped. Resume when ready.")
        pass(5.0)
        assertEquals(0, core.count("playback.play"))
        core.devices.value = Devices(connected = true)
        pass()
        assertEquals(1, core.count("playback.play"))
        assertTrue(core.playback.value.playing)
    }

    @Test
    fun `a play button without a server that answers plays after ten seconds`() {
        core.devices.value = Devices()
        core.playback.value = song(playing = false)
        keeper.play()
        keeper.cameToForeground()
        pass(9.0)
        assertFalse(core.playback.value.playing)
        pass(2.0)
        assertTrue(core.playback.value.playing)
    }

    @Test
    fun `a play button in an app that has played before plays once the service is in the foreground`() {
        open()
        play()
        keeper.pause()
        hide()
        pass(3600.0)
        core.devices.value = Devices()
        keeper.play()
        pass()
        assertFalse("Android would let nobody hear it.", core.playback.value.playing)
        keeper.cameToForeground()
        pass()
        assertTrue(core.playback.value.playing)
    }

    @Test
    fun `a skip in a hidden app that is paused plays once the service is in the foreground`() {
        for ((skip, name) in listOf<Pair<() -> Unit, String>>(
            keeper::next to "playback.next", keeper::previous to "playback.previous", { keeper.playAt(2) } to "queue.playAt index=2",
        )) {
            open()
            play()
            keeper.pause()
            hide()
            pass(3600.0)
            core.told.clear()
            skip()
            pass()
            assertEquals("Android would let nobody hear it.", 0, core.count(name))
            assertTrue(hasService)
            keeper.cameToForeground()
            pass()
            assertEquals(1, core.count(name))
            assertEquals("The skip itself begins to play.", 0, core.count("playback.play"))
            page = Robolectric.buildActivity(Activity::class.java)
        }
    }

    @Test
    fun `a skip while a play still waits comes after it, and not after a pause`() {
        open()
        hide()
        pass(3600.0)
        keeper.play()
        keeper.next()
        pass()
        assertEquals(0, core.count("playback"))
        keeper.cameToForeground()
        pass()
        assertEquals(listOf("playback.play", "playback.next"), core.told.filter { it.startsWith("playback") })

        keeper.pause()
        pass(3600.0)
        core.told.clear()
        keeper.play()
        keeper.next()
        keeper.pause()
        pass(60.0)
        assertEquals(0, core.count("playback.next"))
    }

    @Test
    fun `a skip reaches music that plays or an app that is visible at once`() {
        open()
        keeper.next()
        pass()
        assertEquals(1, core.count("playback.next"))
        play()
        hide()
        keeper.next()
        pass()
        assertEquals(2, core.count("playback.next"))
    }

    @Test
    fun `a play button where nobody is signed in shows that it starts, and gives up`() {
        keeper.play()
        assertEquals(Shown(reason = Shown.Reason.STARTS, wants = true, waits = true), keeper.shown.value)
        assertTrue(hasService)
        pass(13.0)
        assertTrue(keeper.shown.value.isNothing)
        assertFalse(hasService)
        assertEquals(0, core.count("playback"))
    }

    @Test
    fun `a play button starts nothing on another device`() {
        core.devices.value = Devices()
        core.playback.value = song(playing = false)
        keeper.play()
        keeper.cameToForeground()
        pass(1.0)
        // The connection tells that the account's playback has moved to another device, which is paused.
        core.playback.value = song(playing = false).copy(remote = true)
        core.devices.value = Devices(connected = true)
        pass(2.0)
        assertEquals(0, core.count("playback.play"))
        assertTrue(keeper.shown.value.isNothing)
    }

    @Test
    fun `a skip after a play button that starts nothing does not reach the other device`() {
        core.devices.value = Devices()
        core.playback.value = song(playing = false)
        keeper.play()
        keeper.next()
        keeper.cameToForeground()
        pass(1.0)
        core.playback.value = song().copy(remote = true)
        core.devices.value = Devices(connected = true)
        pass(60.0)
        assertEquals(0, core.count("playback"))
        assertTrue(keeper.shown.value.isNothing)
    }

    @Test
    fun `a pause ends a play that still waits`() {
        core.playback.value = song(playing = false)
        keeper.play()
        pass(1.0)
        keeper.pause()
        pass(60.0)
        assertEquals(0, core.count("playback.play"))
    }

    // Books and episodes

    @Test
    fun `a play button after a restart waits for the book, which only the server names`() {
        core.devices.value = Devices()
        keeper.play()
        keeper.cameToForeground()
        pass(7.0)
        core.devices.value = Devices(connected = true, recovery = "Previous local playback stopped. Resume when ready.")
        pass()
        assertEquals(Shown(reason = Shown.Reason.STARTS, wants = true, waits = true), shown)
        core.playback.value = book(playing = false)
        core.devices.value = Devices(connected = true)
        pass()
        assertTrue(core.playback.value.playing)
        assertEquals(Shown(core.playback.value, wants = true), shown)
    }

    @Test
    fun `the card after a restart offers the book that was played after the music`() {
        core.devices.value = Devices()
        core.playback.value = song(playing = false)
        keeper
        val card = CoroutineScope(Dispatchers.Main).async { keeper.lastMusic() }
        pass(5.0)
        assertTrue("It keeps the connection that names the book.", isConnected)
        assertFalse(card.isCompleted)
        core.playback.value = book(playing = false)
        core.devices.value = Devices(connected = true)
        pass(2.0)
        assertEquals(book(playing = false), card.getCompleted())
        assertFalse(isConnected)
    }

    /** The app has just started without a connection. Its queue has a song, and a book played after that. */
    private fun restartAfterBook() {
        core.devices.value = Devices(awaitsSpoken = true)
        core.playback.value = song(playing = false)
        keeper
    }

    @Test
    fun `a play button without a connection waits for the book and starts no song`() {
        restartAfterBook()
        keeper.play()
        keeper.cameToForeground()
        pass(300.0)
        assertEquals(0, core.count("playback"))
        assertEquals(Shown(reason = Shown.Reason.STARTS, wants = true, waits = true), shown)
        assertTrue(isConnected && isAwake && hasService)
        core.playback.value = book(playing = false)
        core.devices.value = Devices(connected = true)
        pass()
        assertTrue(core.playback.value.playing)
        assertEquals(Shown(core.playback.value, wants = true), shown)
    }

    @Test
    fun `a book that is back plays and is offered also when the news of the devices overtakes it`() {
        restartAfterBook()
        val late = object : PlaybackCore by core {
            // Whoever has followed for a while hears of each change a moment later than whoever asks now.
            override val playback = flow {
                var isFirst = true
                core.playback.collect {
                    if (!isFirst) delay(50)
                    isFirst = false
                    emit(it)
                }
            }
        }
        PlaybackKeeper(app, late).use { keeper ->
            keeper.play()
            keeper.cameToForeground()
            val card = CoroutineScope(Dispatchers.Main).async { keeper.lastMusic() }
            pass(3.0)
            core.playback.value = book(playing = false)
            core.devices.value = Devices(connected = true)
            pass(0.02)
            assertEquals(1, core.count("playback.play"))
            assertEquals("book-1#2", card.getCompleted()?.id)
        }
    }

    @Test
    fun `a play button gives up a book that does not come, without a word and without a song`() {
        restartAfterBook()
        keeper.play()
        keeper.cameToForeground()
        pass(620.0)
        assertEquals(0, core.count("playback"))
        assertTrue(shown.isNothing)
        assertFalse(isConnected || isAwake || hasService)

        // The next press waits again. This time the server says that the book is no longer there.
        keeper.play()
        keeper.cameToForeground()
        pass(60.0)
        assertTrue(shown.wants)
        core.devices.value = Devices(connected = true)
        pass()
        assertEquals(0, core.count("playback"))
        assertTrue(shown.isNothing)
    }

    @Test
    fun `a play button lets go of a book at once when the server cannot say what played`() {
        restartAfterBook()
        keeper.play()
        keeper.cameToForeground()
        pass(3.0)
        // The connection stands, and the core has asked often enough.
        core.devices.value = Devices(recovery = UNANSWERED, awaitsSpoken = true)
        pass(3.0)
        assertTrue(shown.wants)
        core.devices.value = Devices(connected = true, recovery = UNANSWERED, recoveryRetryable = true)
        pass(2.0)
        assertTrue(shown.isNothing)
        assertFalse(isConnected || isAwake || hasService)
        assertEquals(0, core.count("playback"))
    }

    @Test
    fun `the music that follows the book is offered and played as any other`() {
        restartAfterBook()
        keeper.play()
        pass(1.0)
        keeper.pause()
        core.playback.value = book(playing = false)
        core.devices.value = Devices(connected = true)
        pass()
        page.setup()
        core.playback.value = song(playing = false)
        pass()
        assertEquals(core.playback.value, shown.music)
        hide()
        pass(5.0)
        val card = CoroutineScope(Dispatchers.Main).async { keeper.lastMusic() }
        pass()
        assertEquals("song-1", card.getCompleted()?.id)
        keeper.play()
        keeper.cameToForeground()
        pass()
        assertTrue(core.playback.value.playing)
    }

    @Test
    fun `the queue of before stays old when a book has played on another device`() {
        restartAfterBook()
        core.playback.value = book().copy(remote = true)
        core.devices.value = Devices(connected = true)
        pass()
        core.playback.value = song(playing = false)
        pass()
        keeper.play()
        keeper.cameToForeground()
        pass(5.0)
        assertEquals(0, core.count("playback"))
        assertTrue(shown.isNothing)
        val card = CoroutineScope(Dispatchers.Main).async { keeper.lastMusic() }
        pass(11.0)
        assertNull(card.getCompleted())
    }

    @Test
    fun `the card after a restart without a connection offers no song in place of the book`() {
        restartAfterBook()
        val card = CoroutineScope(Dispatchers.Main).async { keeper.lastMusic() }
        pass(11.0)
        assertNull(card.getCompleted())
    }

    @Test
    fun `a song that is played in the app takes the place of the book that is awaited`() {
        restartAfterBook()
        page.setup()
        play()
        assertEquals(core.playback.value, shown.music)
        core.devices.value = Devices()
        keeper.pause()
        pass()
        val card = CoroutineScope(Dispatchers.Main).async { keeper.lastMusic() }
        pass(11.0)
        assertEquals(song(playing = false), card.getCompleted())
    }

    @Test
    fun `the service stays while the core asks whether a book was heard elsewhere`() {
        open(book(playing = false))
        hide()
        pass(3600.0)
        core.playsAfter = CompletableDeferred()
        keeper.play()
        keeper.cameToForeground()
        pass(3.0)
        assertTrue(shown.wants && shown.waits && isConnected && hasService)
        core.playsAfter?.complete(Unit)
        pass()
        assertEquals(Shown(core.playback.value, wants = true), shown)
    }

    @Test
    fun `another chapter and the skips of a book that is paused start nothing`() {
        open(book(playing = false))
        hide()
        pass(3600.0)
        core.told.clear()
        keeper.next()
        keeper.previous()
        keeper.skipBack()
        keeper.skipForward()
        pass()
        assertEquals(listOf("playback.next", "playback.previous", "spoken.skipBack", "spoken.skipForward"), core.told)
        assertFalse(shown.wants)
    }

    @Test
    fun `a book that the server prepares waits`() {
        open(book().copy(preparing = true))
        assertTrue(isAwake)
        assertEquals(Shown(core.playback.value, wants = true, waits = true), shown)
    }

    @Test
    fun `the wait for the file of an episode keeps a hidden app, and its failure lets go`() {
        open()
        core.showGetting()
        pass()
        assertEquals(Shown(core.playback.value, wants = true, waits = true, getting = core.getting.value), shown)
        hide()
        pass(600.0)
        assertTrue(hasService && isConnected && isAwake)
        core.showGetting(failure = "This episode is no longer in your libraries.")
        pass(5.0)
        assertEquals(Shown(core.playback.value, getting = core.getting.value), shown)
        assertFalse(hasService || isConnected || isAwake)
    }

    @Test
    fun `the wait for the file of an episode is not that of what a party plays`() {
        open()
        core.showGetting()
        core.playback.value = song()
        pass()
        assertNull(shown.getting)
    }

    @Test
    fun `controls that were taken away come back with the next music`() {
        open()
        play()
        keeper.putAway()
        pass()
        assertFalse(core.playback.value.playing)
        assertTrue(keeper.shown.value.isNothing)
        play()
        assertEquals(song(), keeper.shown.value.music)
    }
}
