package app.baander.tv

import android.os.Looper
import androidx.activity.ComponentActivity
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import app.baander.await
import java.time.Duration
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** Android has ended the app on a TV. The client core asks again who is there, and the pages wait for that member. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w960dp-h540dp-land-xhdpi")
class TvRestorationTest {
    @get:Rule(order = 0)
    val device = TvDevice()

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<ComponentActivity>()
    private val android = StateRestorationTester(compose)
    private val remote = Remote(compose)
    private var tv = tvOf(member("Grethe", isActive = true), member("Jonas"))

    /** The next turn of the same member begins at the start. */
    private fun endTheTurn() {
        val before = tv.household.turn
        tv.core.end("live", "member_changed")
        compose.waitUntil(10_000) {
            shadowOf(Looper.getMainLooper()).idleFor(Duration.ofMillis(200))
            tv.household.turn > before
        }
        remote.awaitFocus("Low Tide Radio")
    }

    /** In an album, in the second turn of the same member. */
    private fun openAlbumAndEndTheApp() {
        android.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        endTheTurn()
        remote.ok()
        remote.awaitFocus("Play")
        tv = tvOf(member("Grethe"), member("Jonas"))
        android.emulateSavedInstanceStateRestore()
        remote.awaitFocus("Grethe")
    }

    @Test
    fun theMemberWhoIsChosenAgainFindsTheirPageWithItsFocus() {
        android.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.right()
        remote.ok()
        remote.awaitFocus("Play")
        remote.right()
        remote.right()
        val song = remote.focused
        tv = tvOf(member("Grethe"), member("Jonas"))
        android.emulateSavedInstanceStateRestore()
        remote.awaitFocus("Grethe")
        // The news of the choice can be here before the answer to it.
        tv.core.show("members", household(member("Grethe", isActive = true), member("Jonas")))
        remote.ok()
        remote.awaitFocus(song)
        remote.back()
        remote.awaitFocus("Glass Harbour")
    }

    @Test
    fun itIsTheirLastTurnThatComesBack() {
        openAlbumAndEndTheApp()
        remote.ok()
        compose.await("Breakwater")
        // Within the app each turn begins at the start.
        endTheTurn()
    }

    @Test
    fun nobodyElseGetsThePagesOfAMember() {
        openAlbumAndEndTheApp()
        remote.right()
        remote.awaitFocus("Jonas")
        remote.ok()
        remote.awaitFocus("Low Tide Radio")
        remote.go(Entry.Who)
        remote.awaitFocus("Jonas")
        remote.left()
        remote.awaitFocus("Grethe")
        remote.ok()
        compose.await("Recently played")
        assertEquals(0, compose.onAllNodes(hasText("Breakwater")).fetchSemanticsNodes().size)
    }
}
