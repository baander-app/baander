package app.baander.playback.service

import android.app.Activity
import android.app.ActivityManager
import android.app.Notification
import android.app.NotificationManager
import android.content.Intent
import android.content.pm.PackageManager
import android.graphics.Color
import android.graphics.drawable.BitmapDrawable
import android.media.AudioAttributes
import android.media.AudioFocusRequest
import android.media.AudioManager
import android.net.ConnectivityManager
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import androidx.test.runner.lifecycle.ActivityLifecycleMonitorRegistry
import androidx.test.runner.lifecycle.Stage
import app.baander.playback.json
import app.baander.playback.until
import java.io.FileInputStream
import java.util.concurrent.FutureTask
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith

/** The service with the client core, the app's player and what Android does with them. */
@RunWith(AndroidJUnit4::class)
class PlaybackServiceTest {
    private val instrumentation = InstrumentationRegistry.getInstrumentation()
    private val app = ApplicationProvider.getApplicationContext<TestApplication>()
    private val activities = app.getSystemService(ActivityManager::class.java)
    private val audio = app.getSystemService(AudioManager::class.java)
    private lateinit var page: Activity

    private fun <Value> onMain(what: () -> Value): Value = FutureTask(what).also(instrumentation::runOnMainSync).get()

    /** What the service shows. */
    private val shown get() = onMain { app.playback.shown.value }

    @Suppress("DEPRECATION") // It still lists the services of the app itself.
    private val service get() = activities.getRunningServices(100).firstOrNull { it.service.className == PlaybackService::class.java.name }

    private val isPlaying get() = shown.run { wants && !waits }
    private val title get() = shown.music?.title

    /** What `adb shell` prints for this command, which gets no pipes and no quotes. */
    private fun shell(command: String): String = instrumentation.uiAutomation.executeShellCommand(command).use {
        FileInputStream(it.fileDescriptor).readBytes().decodeToString()
    }

    private fun press(button: String) = shell("input keyevent KEYCODE_MEDIA_$button")

    @Before
    fun open() {
        page = instrumentation.startActivitySync(Intent(app, PageActivity::class.java).addFlags(Intent.FLAG_ACTIVITY_NEW_TASK))
    }

    @After
    fun end() {
        onMain {
            page.finish()
            app.end()
        }
        until("the end of the service") { service == null }
    }

    private fun play(vararg songs: String) {
        runBlocking { app.running.start(*songs) }
        until("the music") { isPlaying && service?.foreground == true }
    }

    private fun hide() {
        shell("input keyevent KEYCODE_HOME")
        until("the home screen") { onMain { ActivityLifecycleMonitorRegistry.getInstance().getLifecycleStageOf(page) } == Stage.STOPPED }
    }

    @Test
    fun musicGoesOnInTheBackgroundWithTheNextSong() {
        play("gold-3", "silver-60")
        hide()
        until("the next song") { isPlaying && title == "silver-60" }
        assertTrue(service?.foreground == true)
        press("PAUSE")
        until("the pause") { !shown.wants }
        press("PLAY")
        until("the music") { isPlaying }
        press("PREVIOUS")
        until("the first song") { title == "gold-3" }
        press("NEXT")
        until("the second song") { title == "silver-60" }
    }

    @Test
    fun theNotificationShowsTheSongWithItsCover() {
        play("gold-60")
        val notifications = app.getSystemService(NotificationManager::class.java)
        // The song has no cover yet when the notification appears.
        until("the cover") { notifications.activeNotifications.singleOrNull()?.notification?.getLargeIcon() != null }
        val notification = notifications.activeNotifications.single().notification
        assertEquals("gold-60", "${notification.extras.getCharSequence(Notification.EXTRA_TITLE)}")
        val cover = (notification.getLargeIcon().loadDrawable(app) as BitmapDrawable).bitmap
        assertEquals(Color.BLUE, cover.getPixel(cover.width / 2, cover.height / 2))
    }

    @Test
    fun aBookPlaysInTheBackgroundByItsChaptersAndTheQueueWaits() {
        play("gold-60")
        runBlocking { app.running.client.perform("spoken.start", json("""{"item":"tones"}""")) }
        until("the book") { isPlaying && title == "Low Tide" }
        hide()
        val notification = app.getSystemService(NotificationManager::class.java)
        val buttons = { notification.activeNotifications.singleOrNull()?.notification?.actions.orEmpty().map { "${it.title}" } }
        until("the buttons of a book") { "Back 15 seconds" in buttons() && "Forward 30 seconds" in buttons() && "Next chapter" in buttons() }
        assertEquals("The Book of Tones", shown.music?.album)
        press("NEXT")
        until("the next chapter") { isPlaying && title == "Fog" }
        press("PREVIOUS")
        until("its beginning, and then the first chapter") { press("PREVIOUS").let { title == "Low Tide" } }
        assertEquals(1.5, shown.music?.rate)

        runBlocking { app.running.client.perform("spoken.returnToMusic") }
        // The move from one player to the other counts as wanted while it runs.
        until("the song, which waits") { title == "gold-60" && !shown.wants }
        assertFalse(isPlaying)
        press("PLAY")
        until("the music") { isPlaying && title == "gold-60" }
        assertEquals(1.0, shown.music?.rate)
    }

    @Test
    fun musicReturnsAfterACall() {
        play("gold-60")
        hide()
        val call = AudioFocusRequest.Builder(AudioManager.AUDIOFOCUS_GAIN_TRANSIENT).setAudioAttributes(
            AudioAttributes.Builder().setUsage(AudioAttributes.USAGE_VOICE_COMMUNICATION).build(),
        ).setOnAudioFocusChangeListener {}.build()
        audio.requestAudioFocus(call)
        until("silence") { shown.waits && shown.music?.playing == false }
        Thread.sleep(1000)
        assertTrue(service?.foreground == true)
        audio.abandonAudioFocusRequest(call)
        until("the music") { isPlaying }
    }

    /** Only the system itself may tell of it. */
    private fun unplugHeadphones() {
        assumeTrue("This device lets no test unplug headphones.", "uid=0" in shell("su 0 id"))
        shell("su 0 am broadcast -a ${AudioManager.ACTION_AUDIO_BECOMING_NOISY}")
    }

    @Test
    fun unpluggedHeadphonesPauseForGood() {
        play("gold-60")
        hide()
        unplugHeadphones()
        until("the pause") { !shown.wants && shown.music?.playing == false }
        Thread.sleep(1000)
        assertFalse(shown.wants)
    }

    /** The player has the next two songs already, so the server is missed by the one behind them. */
    private fun losesTheServer() {
        app.running.isReachable = false
        runBlocking { app.running.client.perform("queue.playAt", json("""{"index":3}""")) }
        until("the outage") { shown.music?.reconnecting == true }
    }

    @Test
    fun headphonesThatAreUnpluggedInAnOutageLeaveTheLoudspeakerSilent() {
        play("gold-60", "silver-60", "amber-60", "coral-60")
        hide()
        losesTheServer()
        assertTrue(shown.wants && service?.foreground == true)
        unplugHeadphones()
        until("the pause") { !shown.wants }
        app.running.isReachable = true
        Thread.sleep(20_000)
        assertFalse(shown.wants || shown.music?.playing == true)
    }

    @Test
    fun musicReturnsAfterAnOutage() {
        play("gold-60", "silver-60", "amber-60", "coral-60")
        hide()
        losesTheServer()
        app.running.isReachable = true
        until("the music", seconds = 40) { isPlaying }
    }

    @Test
    fun aConnectionThatBecomesMeteredLimitsTheNextSong() {
        val connectivity = app.getSystemService(ConnectivityManager::class.java)
        assumeTrue("This device has no mobile data.", app.packageManager.hasSystemFeature(PackageManager.FEATURE_TELEPHONY))
        play("gold-60", "silver-60")
        hide()
        val converted = { app.running.asked.filter { it.startsWith("/api/stream/track") } }
        try {
            shell("svc wifi disable")
            until("mobile data", seconds = 40) { connectivity.activeNetwork != null && connectivity.isActiveNetworkMetered }
            Thread.sleep(1000)
            assertEquals("The song that plays stays as it is.", "gold-60", title)
            assertTrue(isPlaying)
            press("NEXT")
            until("the next song within the limit") { converted().any { "silver-60" in it } }
            assertTrue(converted().toString(), converted().none { "gold-60" in it })
        } finally {
            shell("svc wifi enable")
        }
        until("the Wi-Fi", seconds = 60) { !connectivity.isActiveNetworkMetered }
    }

    @Test
    fun aMoveBetweenDevicesKeepsAHiddenAppInTheForeground() {
        app.devices.value = Devices(connected = true, transfer = "preparing")
        hide()
        until("the service") { service?.foreground == true }
        app.devices.value = Devices(connected = true)
        until("the end of the service") { service == null }
    }

    @Test
    fun musicOutlivesTheAppBeingSwipedAway() {
        play("gold-60")
        swipeAway()
        Thread.sleep(2000)
        assertTrue(isPlaying && service?.foreground == true)
    }

    @Test
    fun pausedMusicEndsWithTheAppBeingSwipedAway() {
        play("gold-60")
        press("PAUSE")
        until("the pause") { !shown.wants }
        assertTrue(service != null)
        swipeAway()
        until("the end of the service") { service == null }
    }

    private fun swipeAway() = onMain { activities.appTasks.forEach(ActivityManager.AppTask::finishAndRemoveTask) }
}
