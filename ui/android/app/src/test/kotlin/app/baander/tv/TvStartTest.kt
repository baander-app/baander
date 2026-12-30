package app.baander.tv

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithText
import app.baander.HOME_SERVER
import app.baander.PUBLIC_SERVER
import app.baander.await
import app.baander.awaitGone
import app.baander.homeServer
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

private fun pairing(state: String, code: String? = null, more: String = "") =
    """{"state":"$state","code":${code?.let { """{"userCode":"$it","address":"$PUBLIC_SERVER/device","addressWithCode":"","qr":[[true,false],[false,true]]}""" }}$more}"""

/** From the first start of a TV to the choice of who uses it. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w960dp-h540dp-land-xhdpi")
class TvStartTest {
    @get:Rule(order = 0)
    val device = TvDevice()

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<ComponentActivity>()
    private val remote = Remote(compose)

    /** Types on the keyboard of the app, whose first key has the focus. */
    private fun type(text: String, signs: String, columns: Int) {
        var at = 0
        for (sign in text) {
            val to = signs.indexOf(sign)
            // Sideways in the upper row, because the last one can be shorter.
            val rows = to / columns - at / columns
            if (rows < 0) repeat(-rows) { remote.up() }
            repeat((to % columns - at % columns).coerceAtLeast(0)) { remote.right() }
            repeat((at % columns - to % columns).coerceAtLeast(0)) { remote.left() }
            if (rows > 0) repeat(rows) { remote.down() }
            assertEquals("$sign", remote.focused)
            remote.ok()
            at = to
        }
    }

    @Test
    fun aHouseholdFindsItsServerAndSignsTheFirstMemberIn() {
        val tv = tvOf(server = "")
        val core = tv.core
        tv.allowNetwork()
        core.show("servers.nearby", """{"servers":[{"name":"Living room server","url":"$HOME_SERVER"}]}""")
        core.answer("server.check") { homeServer("Living room server") }
        core.answer("server.set") {
            core.show("members", household(server = HOME_SERVER))
            "null"
        }
        core.answer("members.choose") {
            core.show("members", household(member("Grethe", isActive = true), server = HOME_SERVER))
            "null"
        }
        core.show("members.pair", pairing("waiting", "HRBR-4821"))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Living room server")

        remote.ok()
        compose.await("HRBR-4821")
        compose.await("music.baander.app/device")
        assertEquals("Cancel", remote.focused)
        compose.onNodeWithText("Sign in on your phone").assertIsDisplayed()

        core.show("members", household(member("Grethe"), server = HOME_SERVER))
        core.show("members.pair", pairing("completed", "HRBR-4821", ",\"member\":\"grethe\""))
        remote.awaitFocus("Grethe")
        assertNull("The core has begun a turn before somebody chose one", core.last("members.choose"))

        remote.ok()
        remote.awaitFocus("Low Tide Radio")
        assertEquals("""{"member":"grethe"}""", core.last("members.choose"))

        // The one who uses the TV has the focus later, not the one who has signed in last.
        core.show("members", household(member("Jon", isActive = true), member("Grethe"), server = HOME_SERVER))
        remote.awaitFocus("Low Tide Radio")
        remote.left()
        repeat(6) { remote.down() }
        remote.ok()
        remote.awaitFocus("Jon")
    }

    @Test
    fun anAddressIsTypedWithTheArrowsAndOk() {
        val tv = tvOf(server = "")
        tv.allowNetwork()
        tv.hosts["tv.baander.app"] = "203.0.113.5"
        tv.core.refuse("server.check", "There is no Bånder server at this address.", "no_baander_server")
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("a")
        type("https://tv.baander.app", ADDRESS_SIGNS, columns = 9)
        compose.await("https://tv.baander.app")
        remote.down(); remote.down(); remote.down(); remote.down(); remote.down()
        assertEquals("Connect", remote.focused)

        remote.ok()
        compose.await("There is no Bånder server at this address.")
        assertEquals("Connect", remote.focused)
        assertEquals(JsonPrimitive("https://tv.baander.app").toString(), Regex(""""address":("[^"]*")""").find(tv.core.last("server.check")!!)!!.groupValues[1])
    }

    @Test
    fun aServerThatTurnsUpGetsTheFocusOnlyFromSomebodyWhoHasNotBegunToType() {
        val tv = tvOf(server = "")
        tv.allowNetwork()
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("a")
        remote.right()
        tv.core.show("servers.nearby", """{"servers":[{"name":"Living room server","url":"$HOME_SERVER"}]}""")
        compose.await("Living room server")
        assertEquals("b", remote.focused)
        remote.left(); remote.left()
        assertTrue(remote.focused.startsWith("Living room server"))
    }

    @Test
    fun withoutThePermissionTheTvSaysWhatTheNetworkIsForAndAsksOnce() {
        val tv = tvOf(server = "")
        tv.allowsNetwork = true
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Continue")
        assertEquals(emptyList<String>(), tv.asked)
        remote.ok()
        remote.awaitFocus("a")
        assertEquals(listOf("android.permission.ACCESS_LOCAL_NETWORK"), tv.asked)
    }

    @Test
    fun aCodeThatHasExpiredGivesWayToANewOne() {
        val tv = tvOf()
        tv.core.show("members.pair", pairing("waiting", "HRBR-4821"))
        compose.setContent { tv.OnTv() }
        compose.await("HRBR-4821")
        tv.core.show("members.pair", pairing("requesting"))
        compose.awaitGone("HRBR-4821")
        assertEquals("Cancel", remote.focused)
        tv.core.show("members.pair", pairing("waiting", "TIDE-1177"))
        compose.await("TIDE-1177")
        assertEquals("Cancel", remote.focused)
        assertEquals("the sign-ins that the TV has begun", 1, tv.core.followed.count { it == "members.pair" })
    }

    @Test
    fun aSignInThatFailsSaysWhyAndBeginsAgain() {
        val tv = tvOf(member("Grethe"), member("Jon"))
        tv.core.show("members.pair", pairing("failed", more = ",\"error\":\"The code was declined.\""))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        remote.down()
        remote.right()
        assertEquals("Add a member", remote.focused)
        remote.ok()
        compose.await("The code was declined.")
        remote.awaitFocus("Try again")
        remote.ok()
        assertEquals("members.pair retry", tv.core.calls.last())

        remote.back()
        remote.awaitFocus("Add a member")
        assertFalse("The sign-in goes on without its page", tv.core.following.any { it.startsWith("members.pair") })
    }

    @Test
    fun aSignInThatTheCoreHasEndedBeginsAgain() {
        val tv = tvOf()
        tv.core.show("members.pair", pairing("waiting", "HRBR-4821"))
        compose.setContent { tv.OnTv() }
        compose.await("HRBR-4821")
        tv.core.end("members.pair", "pin_not_cleared")
        remote.awaitFocus("Try again")
        tv.core.show("members.pair", pairing("waiting", "TIDE-1177"))
        remote.ok()
        compose.await("TIDE-1177")
        assertEquals(1, tv.core.following.count { it.startsWith("members.pair") })
    }

    @Test
    fun aServerThatIsFoundAfterSomebodyWentBackIsNotTaken() {
        val tv = tvOf(member("Grethe", isActive = true))
        tv.allowNetwork()
        tv.core.show("servers.nearby", """{"servers":[{"name":"Living room server","url":"$HOME_SERVER"}]}""")
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.go(Entry.Settings)
        while (!remote.focused.startsWith("Server")) remote.down()
        remote.ok()
        remote.awaitFocus("Living room server")
        tv.core.isAnswering = false
        remote.ok()
        assertTrue(tv.core.calls.any { it.startsWith("server.check") })
        remote.back()
        remote.awaitFocus("Server")
        tv.core.isAnswering = true
        compose.waitForIdle()
        assertEquals(null, tv.core.last("server.set"))
    }

    @Test
    fun theSettingsAreThereWhenTheLibraryCannotBeRead() {
        val tv = tvOf(member("Grethe", isActive = true))
        val down = """{"rows":[],"value":null,"loading":false,"failure":{"message":"The server cannot be reached.","code":"server_unreachable"}}"""
        tv.core.show("library.libraries", down)
        tv.core.show("library.mediaTypes", down)
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Try again")
        remote.go(Entry.Settings)
        remote.awaitFocus("Your PIN | Off")
        compose.awaitGone("The server cannot be reached.")
    }

    @Test
    fun anotherAccountThanTheExpectedOneCanBecomeAMember() {
        val tv = tvOf(member("Grethe", asks = "approval"))
        tv.core.show("members.pair", pairing("otherAccount", more = ",\"otherAccount\":\"Signe\""))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe | Approve again")
        remote.ok()
        compose.await("Signe has approved this TV instead of Grethe.")
        assertEquals("""members.pair {"member":"grethe"}""", tv.core.following.last { it.startsWith("members.pair") })
        remote.awaitFocus("Add Signe as a new member")
        tv.core.show("members.pair", pairing("waiting", "HRBR-4821"))
        remote.awaitFocus("Cancel")
        remote.back()
        remote.awaitFocus("Grethe")
    }

    @Test
    fun aDeviceThatCannotKeepAKeySaysSo() {
        val tv = tvOf()
        tv.keyStore = tv.keyStore.copy(usable = false, summary = "This device cannot keep the key of a sign-in.")
        compose.setContent { tv.OnTv() }
        compose.await("Nobody can sign in on this device")
        compose.await("This device cannot keep the key of a sign-in.")
    }
}
