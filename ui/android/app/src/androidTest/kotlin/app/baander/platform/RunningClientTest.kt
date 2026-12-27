package app.baander.platform

import android.content.Context
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.client.Bytes
import app.baander.client.ClientFailure
import app.baander.client.Clock
import app.baander.client.DeviceClock
import app.baander.playback.Media3Player
import app.baander.playback.sound.SoundProcessor
import kotlin.time.Duration.Companion.hours
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CoroutineStart
import kotlinx.coroutines.async
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.onEach
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonElement
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class RunningClientTest {
    @get:Rule
    val clients = TestClients()

    private class MovedClock : Clock by DeviceClock {
        @Volatile
        var aheadMillis = 0L

        override fun monotonicMillis() = DeviceClock.monotonicMillis() + aheadMillis
    }

    @Serializable
    private data class Answer(val sender: String)

    @Serializable
    private data class Loudness(val volume: Double)

    @Serializable
    private data class Nearby(val servers: List<JsonElement>)

    @Test
    fun whatBecameDueDuringSleepIsDoneWhenTheDeviceWakes() = clientTest {
        val clock = MovedClock()
        val client = clients.start(clock)
        var isListed = false
        // A server that says nothing more leaves the list after five seconds.
        val gone = async(start = CoroutineStart.UNDISPATCHED) {
            client.watch<Nearby>("servers.nearby").onEach { if (it.servers.isNotEmpty()) isListed = true }.first { isListed && it.servers.isEmpty() }
        }
        val server = """{"name":"Home","url":"http://192.168.1.10","version":"1","api_version":"1","timestamp":"2026-12-26T12:00:00Z"}"""
        client.upload<JsonElement, Answer>("servers.receive", Answer("192.168.1.10"), Bytes(server.encodeToByteArray(), "application/json"))

        // The looper is made to wait for an hour, as when its timers stood still for a night.
        clock.aheadMillis = -1.hours.inWholeMilliseconds
        delay(6.seconds)
        clock.aheadMillis = 0
        check(!gone.isCompleted)

        shell("input keyevent KEYCODE_SLEEP")
        shell("input keyevent KEYCODE_WAKEUP")
        shell("wm dismiss-keyguard")
        withTimeout(30.seconds) { gone.await() }
    }

    @Test
    fun aClientWithAPlayerEndsWithItsPlayerAndTheirThread() = clientTest {
        val context = ApplicationProvider.getApplicationContext<Context>()
        val http = httpClient()
        val sound = SoundProcessor()
        val thread = clientThread()
        val services = PlatformServices(context, http, folder = "test", player = Media3Player(context, thread.looper, http, sound), sound = sound)
        val running = RunningClient(context, services, thread = thread)
        // Only a client with a player knows it.
        running.client.perform("playback.setVolume", Loudness(0.5))
        assertTrue(checkNotNull(services.device.music).audioCodecs.contains("mp3"))
        running.close()
        assertFalse(thread.isAlive)
        val failure = withTimeout(5.seconds) { runCatching { running.client.perform("playback.setVolume", Loudness(0.5)) }.exceptionOrNull() }
        assertEquals("client_ended", (failure as ClientFailure).code)
    }
}
