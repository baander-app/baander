package app.baander.tv

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import app.baander.await
import app.baander.playing.SamplePlaying.showSong
import app.baander.viewing.SampleFilm
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** What the phones of the members send to their TV. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w960dp-h540dp-land-xhdpi")
class TvSendTest {
    @get:Rule(order = 0)
    val device = TvDevice()

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<ComponentActivity>()
    private val remote = Remote(compose)

    private fun count(tv: app.baander.TestApp, name: String) = tv.core.calls.count { it.startsWith("$name ") }

    private fun question(seconds: Int = 30) =
        """{"question":{"member":"signe","name":"Signe","title":"Switch to Signe?","message":"Signe sent a movie to this TV.","secondsLeft":$seconds}}"""

    @Test
    fun aSendAsksWhoeverUsesTheTvAndNoIsTheFirstAnswer() {
        val tv = tvOf(member("Grethe", isActive = true), member("Signe"))
        val film = SampleFilm(tv.core)
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        film.movie()
        remote.awaitFocus("Pause")

        tv.core.show("members.send", question())
        remote.awaitFocus("Decline")
        compose.await("Switch to Signe?")
        compose.await("Signe sent a movie to this TV. Without an answer it is declined in 30 s.")
        tv.core.show("members.send", question(seconds = 29))
        compose.await("declined in 29 s")
        remote.ok()
        assertEquals(1, count(tv, "members.declineSend"))
        tv.core.show("members.send", "{}")
        remote.awaitFocus("Pause")
        assertEquals("The film goes on.", 0, count(tv, "playback.pause") + count(tv, "members.leavePlayer"))

        tv.core.show("members.send", question())
        remote.awaitFocus("Decline")
        remote.right()
        remote.ok()
        assertEquals(1, count(tv, "members.acceptSend"))
        assertEquals(1, count(tv, "members.declineSend"))
    }

    @Test
    fun aSendThatDoesNotPlayLeadsBackToWhatItHasEnded() {
        val tv = tvOf(member("Grethe"), member("Signe", isActive = true))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        tv.core.show("members.send", """{"failure":{"name":"Signe","message":"Signe's send could not be played (unknown).",
            "interrupted":{"member":"grethe","name":"Grethe","position":754,"resumeText":"Resume Grethe's movie"}}}""")
        remote.awaitFocus("Close")
        compose.await("What Signe sent does not play")
        compose.await("Grethe was at 12:34.")
        remote.right()
        assertEquals("Resume Grethe's movie", remote.focused)
        remote.ok()
        assertEquals(1, count(tv, "members.resumeInterrupted"))

        tv.core.show("members.send", """{"failure":{"name":"Signe","message":"Signe's send could not be played (unknown).","interrupted":null}}""")
        remote.awaitFocus("Close")
        remote.ok()
        assertEquals(1, count(tv, "members.dismissSendFailure"))
    }

    @Test
    fun aSendWhileNobodyUsesTheTvTakesThePickerAwayAndShowsWhatPlays() {
        val tv = tvOf(member("Grethe"), member("Signe"))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        tv.core.showSong()
        tv.core.show("members", household(member("Grethe"), member("Signe", isActive = true)))
        compose.await("Lily Broberg")
        remote.awaitFocus("Pause")
        assertEquals("Now playing", compose.activity.getString(Entry.NowPlaying.title))
        remote.left(); remote.left()
        assertTrue("The pages of Signe are there: ${remote.focused}", remote.isOnRail)
    }

    @Test
    fun aSenderWithAPinGetsThePlayerAloneAndIsAskedWhenItIsLeft() {
        val tv = tvOf(member("Grethe"), member("Signe", asks = "pin"))
        val film = SampleFilm(tv.core)
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        tv.core.show("members.send", """{"playerOnly":true}""")
        tv.core.show("members", household(member("Grethe"), member("Signe", isActive = true, hasPin = true)))
        compose.await("Loading…")
        assertEquals("None of her pages is there.", 0, compose.onAllNodes(hasText("Music")).fetchSemanticsNodes().size)
        film.movie()
        remote.awaitFocus("Pause")
        remote.back()
        remote.back()
        assertEquals(1, count(tv, "members.leavePlayer"))
        tv.core.show("members.send", """{"playerOnly":true,"pin":{"member":"signe","name":"Signe"}}""")
        remote.awaitFocus("1")
        compose.await("PIN of Signe")

        // Back goes to the film again.
        remote.back()
        assertEquals(1, count(tv, "members.cancelPin"))
        tv.core.show("members.send", """{"playerOnly":true}""")
        remote.awaitFocus("Pause")

        tv.core.show("members.send", """{"playerOnly":true,"pin":{"member":"signe","name":"Signe"}}""")
        remote.awaitFocus("1")
        tv.core.refuse("members.unlock", "That PIN is incorrect. 4 attempts left.", "pin_wrong")
        remote.ok()
        repeat(4) { remote.down() }
        remote.ok()
        compose.await("That PIN is incorrect. 4 attempts left.")
        tv.core.answer("members.unlock") {
            film.close()
            tv.core.show("members.send", "{}")
            "null"
        }
        repeat(4) { remote.up() }
        repeat(2) { remote.left() }
        assertEquals("1", remote.focused)
        remote.ok()
        repeat(4) { remote.down() }
        remote.ok()
        assertEquals("""{"member":"signe","pin":"1"}""", tv.core.last("members.unlock"))
        remote.awaitFocus("Low Tide Radio")
    }

    @Test
    fun theMusicOfASenderWithAPinHasNoWayIntoTheirLibrary() {
        val tv = tvOf(member("Grethe"), member("Signe", asks = "pin"))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        tv.core.show("members.send", """{"playerOnly":true}""")
        tv.core.show("members", household(member("Grethe"), member("Signe", isActive = true, hasPin = true)))
        tv.core.showSong()
        remote.awaitFocus("Pause")
        assertEquals(0, compose.onAllNodes(hasText("Settings")).fetchSemanticsNodes().size)
        remote.right(); remote.right()
        assertEquals("Queue", remote.focused)
        remote.ok()
        remote.down()
        val song = remote.focused
        remote.menu()
        assertEquals(song, remote.focused)
        remote.back()
        assertEquals(1, count(tv, "members.leavePlayer"))
    }

    @Test
    fun theOnlyMemberWithoutAPinNeedsNoChoiceWhenTheAppStarts() {
        val alone = tvOf(member("Grethe"))
        compose.setContent { alone.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        assertEquals("""{"member":"grethe"}""", alone.core.last("members.choose"))
    }
}
