package app.baander.library

import android.app.ActivityManager
import android.os.Looper
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithTag
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import androidx.lifecycle.Lifecycle
import app.baander.FakeCore
import app.baander.SampleLibrary
import app.baander.awaitPictures
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import java.time.Duration
import kotlin.time.Duration.Companion.nanoseconds
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-mdpi")
class CoversTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    /** Signs one request at a time, as the client core does, and here none before the test wants it. */
    private class SlowCore(private val core: FakeCore) : ClientCore by core {
        val asked = mutableListOf<String>()
        val given = mutableMapOf<String, CompletableDeferred<Unit>>()
        val ended = mutableListOf<String>()

        override suspend fun take(name: String, parameters: JsonObject): ByteArray {
            val address = parameters.getValue("address").jsonPrimitive.content
            asked += "$address ${parameters["pixels"]}"
            try {
                given.getOrPut(address) { CompletableDeferred() }.await()
            } finally {
                ended += address
            }
            return core.take(name, parameters)
        }
    }

    private val core = FakeCore()
    private val slow = SlowCore(core)
    private val covers = Covers(slow, CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate), limit = 200_000)

    private fun show(addresses: List<String>) = compose.setContent {
        CompositionLocalProvider(LocalCovers provides covers) {
            LazyColumn(Modifier.fillMaxSize().testTag("list")) {
                items(addresses.size) { Box(Modifier.size(100.dp)) { Cover(addresses[it], "Low Tide Radio") } }
            }
        }
    }

    /** As for the page of a bookmark that the server has yet to draw. */
    @Test
    fun aPictureThatIsNotReadyIsAskedForAgainAfterTheTimeThatTheServerSays() = runBlocking {
        core.pictures["/covers/1"] = SampleLibrary.picture(20f, 100, 100)
        var asked = 0
        val core = object : ClientCore by core {
            override suspend fun take(name: String, parameters: JsonObject): ByteArray {
                if (asked++ == 0) throw ClientFailure("This page is not drawn yet.", "server_error", 503, "page_not_ready", retryAfterSeconds = 1)
                return this@CoversTest.core.take(name, parameters)
            }
        }
        val begun = System.nanoTime()
        val picture = withTimeout(10.seconds) { Covers(core, this, limit = 200_000).load("/covers/1", IntSize(100, 100)) }
        assertNotNull(picture)
        assertEquals(2, asked)
        assertTrue((System.nanoTime() - begun).nanoseconds >= 1.seconds)
    }

    @Test
    fun aCoverThatHasLeftTheScreenIsNotWaitedForAnyMore() {
        show(List(200) { "/covers/$it" })
        compose.waitForIdle()
        assertTrue("/covers/0 100" in slow.asked)
        compose.onNodeWithTag("list").performScrollToIndex(150)
        compose.waitForIdle()
        assertTrue("/covers/0" in slow.ended)
        assertTrue("/covers/150 100" in slow.asked)
        // Those in sight, and a few that the list has made ready.
        assertTrue("${covers.awaited} are waited for", covers.awaited <= 16)
    }

    @Test
    fun severalRowsWithOneCoverAskForItOnce() {
        core.pictures["/covers/tide"] = SampleLibrary.picture(20f, 300, 300)
        show(List(5) { "/covers/tide" })
        compose.waitForIdle()
        assertEquals(listOf("/covers/tide 100"), slow.asked)
        slow.given.getValue("/covers/tide").complete(Unit)
        compose.awaitPictures(covers)
        // As large as it is shown, and not as large as it came.
        assertEquals(100, covers.kept("/covers/tide", IntSize(100, 100))?.width)
    }

    @Test
    fun theOldestCoversMakeRoomForNewOnes() {
        val addresses = List(9) { "/covers/$it" }
        for (address in addresses) {
            core.pictures[address] = SampleLibrary.picture(20f, 100, 100)
            slow.given[address] = CompletableDeferred(Unit)
        }
        show(addresses)
        compose.waitUntil(5_000) { slow.asked.size == 9 }
        compose.awaitPictures(covers)
        assertTrue("${covers.kept} bytes", covers.kept in 1..200_000)
        val kept = addresses.count { covers.kept(it, IntSize(100, 100)) != null }
        assertTrue("$kept are kept", kept in 1..5)
    }

    @Test
    fun theLargeHeapGivesThePicturesNoMore() {
        val activities = compose.activity.getSystemService(ActivityManager::class.java)
        shadowOf(activities).setMemoryClass(192)
        assertEquals(24 * 1024 * 1024, compose.activity.pictureMemory)
    }

    /** A picture of a server that fails with [failure], until it does not any more. */
    private inner class Outage(var failure: ClientFailure?) {
        private val far = object : ClientCore by core {
            override suspend fun take(name: String, parameters: JsonObject): ByteArray {
                val picture = core.take(name, parameters)
                failure?.let { throw it }
                return picture
            }
        }
        val covers = Covers(far, CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate), limit = 200_000)
        val asked get() = core.calls.count { it.startsWith("library.image") }

        init {
            core.pictures["/covers/tide"] = SampleLibrary.picture(20f, 100, 100)
            core.show("live", """{"status":"current"}""")
            compose.setContent {
                CompositionLocalProvider(LocalCovers provides covers) { Box(Modifier.size(100.dp)) { Cover("/covers/tide", "Low Tide Radio") } }
            }
            compose.waitForIdle()
            assertEquals(1, asked)
        }

        /** Lets time pass, in which the live connection notices nothing. */
        fun letPass(seconds: Long) {
            shadowOf(Looper.getMainLooper()).idleFor(Duration.ofSeconds(seconds))
            compose.waitForIdle()
        }

        fun assertIsThere() {
            compose.awaitPictures(covers)
            assertEquals(100, covers.kept("/covers/tide", IntSize(100, 100))?.width)
        }
    }

    private fun returnAfter(failure: ClientFailure) {
        val outage = Outage(failure)
        // The live connection notices later than the picture that the server is gone.
        core.show("live", """{"status":"connecting"}""")
        compose.waitForIdle()
        outage.failure = null
        assertEquals(1, outage.asked)
        core.show("live", """{"status":"current"}""")
        outage.assertIsThere()
        assertEquals(2, outage.asked)
    }

    @Test
    fun aCoverIsAskedForAgainOnceTheServerIsBack() = returnAfter(ClientFailure("The server cannot be reached.", "server_unreachable"))

    @Test
    fun aCoverIsAskedForAgainOnceTheGatewayHasAServerAgain() = returnAfter(ClientFailure("Bad gateway.", "http_502", 502))

    @Test
    fun aCoverIsAskedForAgainWhenTheLiveConnectionHasNoticedNothing() {
        val outage = Outage(ClientFailure("The server did not answer in time.", "server_timeout"))
        outage.letPass(5)
        assertEquals(1, outage.asked)
        outage.failure = null
        outage.letPass(60)
        outage.assertIsThere()
        assertEquals(2, outage.asked)
    }

    @Test
    fun aCoverThatTheServerRefusesIsNotAskedForAgain() {
        val outage = Outage(ClientFailure("The server is being updated.", "maintenance", 503, reason = "maintenance"))
        outage.letPass(600)
        assertEquals(1, outage.asked)
    }

    @Test
    fun nobodyAsksForACoverWhileTheAppIsHidden() {
        val outage = Outage(ClientFailure("The server cannot be reached.", "server_unreachable"))
        compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)
        outage.letPass(600)
        assertEquals(1, outage.asked)
        outage.failure = null
        compose.activityRule.scenario.moveToState(Lifecycle.State.RESUMED)
        outage.assertIsThere()
        assertEquals(2, outage.asked)
    }

    @Test
    fun aPictureThatDoesNotComeLeavesItsPlaceEmpty() {
        show(listOf("/covers/none"))
        slow.given.getValue("/covers/none").complete(Unit)
        compose.awaitPictures(covers)
        assertNull(covers.kept("/covers/none", IntSize(100, 100)))
    }
}
