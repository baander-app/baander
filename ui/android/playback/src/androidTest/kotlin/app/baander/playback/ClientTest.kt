package app.baander.playback

import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.takeWhile
import kotlinx.coroutines.flow.toList
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.json.JsonObject
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** The client core orders, and the player plays: one song as it is and one that the server converts. */
@RunWith(AndroidJUnit4::class)
class ClientTest {
    @get:Rule
    internal val files = FileServer()
    private val running by lazy { TestClient(ApplicationProvider.getApplicationContext()) { files.address("$it.flac") } }
    private val client get() = running.client

    @After
    fun close() = running.close()

    private fun clientTest(body: suspend () -> Unit) = runBlocking { withTimeout(30.seconds) { body() } }

    @Test
    fun theQueuePlaysToItsEnd() = clientTest {
        running.start("first", "converted")
        val states = client.watch<JsonObject>("playback")
            .takeWhile { it.text("kind") == "" || it.text("playing") == "true" || it.text("title") != "converted" }.toList()
        val played = states.filter { it.text("playing") == "true" }.map { it.text("title") }.distinct()
        assertEquals(listOf("first", "converted"), played)
        assertTrue(states.toString(), states.none { !it.text("message").isNullOrEmpty() })
        assertEquals(1, running.asked.count { it.startsWith("/api/stream/track") })
    }

    @Test
    fun aPauseAndAJumpReachThePlayer() = clientTest {
        running.start("converted")
        client.watch<JsonObject>("playback").first { it.text("playing") == "true" && it.text("canSeek") == "true" }
        client.perform("playback.pause")
        client.perform("playback.seek", json("""{"position":0.5}"""))
        client.watch<JsonObject>("playback.position").first { (it.text("position")?.toDouble() ?: 0.0) in 0.49..0.51 }
        client.perform("playback.play")
        client.watch<JsonObject>("playback.position").first { (it.text("position")?.toDouble() ?: 0.0) > 0.8 }
    }
}
