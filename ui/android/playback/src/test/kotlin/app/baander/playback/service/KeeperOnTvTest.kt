package app.baander.playback.service

import android.app.Activity
import android.app.UiModeManager
import android.content.Intent
import android.content.pm.PackageManager
import android.content.res.Configuration
import android.media.AudioDeviceInfo
import android.media.AudioFormat
import android.media.AudioManager
import android.view.Display
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import com.google.common.collect.ImmutableList
import java.util.concurrent.TimeUnit
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.Robolectric
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config
import org.robolectric.shadows.AudioDeviceInfoBuilder
import org.robolectric.shadows.AudioProfileBuilder
import org.robolectric.shadows.ShadowDisplayManager
import org.robolectric.shadows.ShadowLooper
import org.robolectric.shadows.ShadowPowerManager

/** The keeper on a TV, whose household has no other devices. */
@RunWith(AndroidJUnit4::class)
@Config(application = TestApplication::class)
class KeeperOnTvTest {
    private val app = ApplicationProvider.getApplicationContext<TestApplication>()
    private val core = app.core
    private val keeper by lazy { app.playback }
    private val page = Robolectric.buildActivity(Activity::class.java)

    @Before
    fun beATv() {
        shadowOf(app.packageManager).setSystemFeature(PackageManager.FEATURE_LEANBACK, true)
        // Media3 looks at this one.
        shadowOf(app.getSystemService(UiModeManager::class.java)).setCurrentModeType(Configuration.UI_MODE_TYPE_TELEVISION)
        app.isHousehold = true
    }

    @After
    fun end() = keeper.close()

    private fun open(playback: Playback) {
        keeper
        page.setup()
        core.playback.value = playback
        pass()
    }

    private fun home() {
        page.pause().stop()
        pass()
    }

    private fun screen(isOn: Boolean) {
        app.sendBroadcast(Intent(if (isOn) Intent.ACTION_SCREEN_ON else Intent.ACTION_SCREEN_OFF))
        pass()
    }

    private val isAwake get() = ShadowPowerManager.getLatestWakeLock()?.isHeld == true
    private val hasService get() = shadowOf(app).boundServiceConnections.isNotEmpty()
    private val connection get() = core.last("live.pause", "live.resume")

    @Test
    fun `a film pauses at home, before the connection closes, and has no controls`() {
        open(song().copy(kind = "video"))
        home()
        assertFalse(core.playback.value.playing)
        assertTrue(keeper.shown.value.isNothing)
        assertFalse(hasService)
        pass(2.0)
        assertEquals("live.pause", connection)
        assertTrue(core.told.indexOf("playback.pause") < core.told.indexOf("live.pause"))
        assertFalse(isAwake)
    }

    @Test
    fun `music goes on at home with controls, and sends find nobody who sees them`() {
        open(song())
        home()
        pass(3600.0)
        assertTrue(core.playback.value.playing && isAwake && hasService)
        assertEquals(song(), keeper.shown.value.music)
        assertEquals(null, connection)
        assertEquals("live.picture shown=false", core.last("live.picture"))
    }

    @Test
    fun `music that is paused at home can go on for ten minutes`() {
        open(song())
        home()
        keeper.pause()
        pass(590.0)
        assertEquals("The core would forget the music.", null, connection)
        assertEquals(song(playing = false), keeper.shown.value.music)
        keeper.play()
        keeper.cameToForeground()
        pass()
        assertTrue(core.playback.value.playing)

        keeper.pause()
        pass(602.0)
        assertEquals("live.pause", connection)
        assertFalse(isAwake)
    }

    @Test
    fun `the screen that goes off ends music at once`() = switchOffDuring(song())

    @Test
    fun `the screen that goes off ends a film at once`() = switchOffDuring(song().copy(kind = "video"))

    private fun switchOffDuring(playback: Playback) {
        open(playback)
        screen(isOn = false)
        assertEquals("live.pause standby=true", connection)
        core.playback.value = Playback()
        home()
        pass(5.0)
        assertEquals("Hiding the page adds nothing.", 1, core.count("live.pause"))
        assertTrue(keeper.shown.value.isNothing)
        assertFalse(hasService || isAwake)

        screen(isOn = true)
        assertEquals("Nobody sees the app yet.", "live.pause standby=true", connection)
        page.start().resume()
        pass()
        assertEquals("live.resume", connection)
    }

    @Test
    fun `the core hears of standby also when the app was hidden long before`() {
        open(Playback())
        home()
        pass(60.0)
        assertEquals("live.pause", connection)
        screen(isOn = false)
        assertEquals("live.pause standby=true", connection)
    }

    @Test
    fun `music that a call holds ends with the screen, and does not come back`() {
        open(song())
        app.report(AudioManager.AUDIOFOCUS_LOSS_TRANSIENT)
        screen(isOn = false)
        assertTrue(keeper.shown.value.isNothing)
        app.report(AudioManager.AUDIOFOCUS_GAIN)
        assertEquals(0, core.count("playback.play"))
    }

    @Test
    fun `a play button does not wait for devices that a household does not have`() {
        core.playback.value = song(playing = false)
        keeper.play()
        keeper.cameToForeground()
        pass(0.1)
        assertTrue(core.playback.value.playing)
    }

    @Test
    fun `the core is told what the TV plays of films, and again when a receiver changes that`() {
        open(Playback())
        val received = { core.last("device.changed").orEmpty().contains("ac3") }
        awaitOutputs { core.count("device.changed") == 1 }
        assertFalse(received())

        val sound = AudioProfileBuilder.newBuilder().setFormat(AudioFormat.ENCODING_AC3).setChannelMasks(intArrayOf(AudioFormat.CHANNEL_OUT_5POINT1))
            .setSamplingRates(intArrayOf(48_000)).build()
        val receiver = AudioDeviceInfoBuilder.newBuilder().setType(AudioDeviceInfo.TYPE_HDMI).setProfiles(ImmutableList.of(sound)).build()
        shadowOf(app.getSystemService(AudioManager::class.java)).addOutputDeviceWithDirectProfiles(receiver)
        awaitOutputs(received)
        assertTrue(core.last("device.changed").orEmpty(), received())

        // A film that changes the frame rate of the screen changes nothing of it.
        ShadowDisplayManager.changeDisplay(Display.DEFAULT_DISPLAY, "w960dp-h540dp-land-xhdpi")
        awaitOutputs { core.count("device.changed") > 2 }
        assertEquals(2, core.count("device.changed"))
    }

    /** The decoders are listed on another thread. */
    private fun awaitOutputs(isTold: () -> Boolean) {
        val end = System.nanoTime() + 3_000_000_000
        while (!isTold() && System.nanoTime() < end) {
            Thread.sleep(10)
            ShadowLooper.idleMainLooper(10, TimeUnit.MILLISECONDS)
            for (looper in ShadowLooper.getAllLoopers()) shadowOf(looper).idleFor(10, TimeUnit.MILLISECONDS)
        }
    }
}
