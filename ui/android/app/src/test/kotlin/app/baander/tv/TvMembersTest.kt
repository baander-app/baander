package app.baander.tv

import android.os.Looper
import androidx.activity.ComponentActivity
import androidx.compose.runtime.snapshots.Snapshot
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithText
import app.baander.await
import app.baander.awaitGone
import app.baander.client.ClientFailure
import java.time.Duration
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** The members of a TV: the choice of one or several, their PINs and signing them out. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w960dp-h540dp-land-xhdpi")
class TvMembersTest {
    @get:Rule(order = 0)
    val device = TvDevice()

    @get:Rule(order = 1)
    val compose = createAndroidComposeRule<ComponentActivity>()
    private val remote = Remote(compose)

    /** Types the same digit four times and goes on. */
    private fun enterPin(digit: Int) {
        remote.awaitFocus("1")
        repeat(digit - 1) { remote.right() }
        repeat(4) { remote.ok() }
        repeat(4) { remote.down() }
        assertEquals("Continue", remote.focused)
        remote.ok()
    }

    @Test
    fun aMemberWithAPinIsAskedForItAndAWrongOneShowsTheSentenceOfTheCore() {
        val tv = tvOf(member("Grethe"), member("Signe", asks = "pin"))
        val core = tv.core
        core.refuse("members.unlock", "That PIN is incorrect. 4 attempts left.", "pin_wrong")
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        remote.right()
        assertEquals("Signe | PIN", remote.focused)
        remote.ok()
        compose.await("PIN of Signe")
        enterPin(2)
        compose.await("That PIN is incorrect. 4 attempts left.")
        assertEquals("""{"member":"signe","pin":"2222"}""", core.last("members.unlock"))
        assertEquals("Continue", remote.focused)
        // What was typed is gone.
        compose.await("4 to 12 digits")

        core.answer("members.unlock") {
            core.show("members", household(member("Grethe"), member("Signe", isActive = true, hasPin = true)))
            "null"
        }
        repeat(4) { remote.up() }
        repeat(4) { remote.ok() }
        repeat(4) { remote.down() }
        remote.ok()
        remote.awaitFocus("Low Tide Radio")
    }

    @Test
    fun theSentenceAboutALockGoesWithTheLock() {
        val tv = tvOf(member("Signe", asks = "pin"))
        val core = tv.core
        core.answer("members.unlock") {
            core.show("members", household(member("Signe", asks = "pin", lockedFor = 60)))
            throw ClientFailure("Locked for 60 seconds.", "pin_locked")
        }
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Signe")
        remote.ok()
        enterPin(1)
        compose.await("Locked for 60 seconds.")
        core.show("members", household(member("Signe", asks = "pin")))
        compose.awaitGone("Locked for 60 seconds.")
        assertEquals("Continue", remote.focused)
    }

    @Test
    fun whoeverHasForgottenThePinApprovesTheTvAgain() {
        val tv = tvOf(member("Signe", asks = "pin"))
        val core = tv.core
        core.show("members.pair", """{"state":"waiting","code":{"userCode":"HRBR-4821","address":"https://music.baander.app/device","qr":[]}}""")
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Signe")
        remote.ok()
        remote.awaitFocus("1")
        repeat(5) { remote.down() }
        assertEquals("Forgot the PIN?", remote.focused)
        remote.ok()
        compose.await("Signe has to approve this TV again.")
        assertEquals("""members.pair {"member":"signe","forgetPin":true}""", core.following.last { it.startsWith("members.pair") })
        core.show("members", household(member("Signe")))
        core.show("members.pair", """{"state":"completed","member":"signe"}""")
        remote.awaitFocus("Signe")
    }

    @Test
    fun whoeverSignsInGetsTheFocusAlsoWhenTheNewsOfThemComesLate() {
        val tv = tvOf(member("Grethe"), member("Jon"))
        tv.core.show("members.pair", """{"state":"waiting","code":{"userCode":"HRBR-4821","address":"https://music.baander.app/device","qr":[]}}""")
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        remote.down()
        remote.right()
        remote.ok()
        remote.awaitFocus("Cancel")
        tv.core.show("members.pair", """{"state":"completed","member":"signe"}""")
        remote.awaitFocus("Add a member")
        compose.mainClock.advanceTimeBy(1_000)
        tv.core.show("members", household(member("Grethe"), member("Jon"), member("Signe")))
        remote.awaitFocus("Signe")
    }

    @Test
    fun severalMembersWatchTogetherAndThoseWithAPinEnterItFirst() {
        val tv = tvOf(member("Grethe"), member("Signe", asks = "pin"), member("Jon"))
        val core = tv.core
        core.answer("together.start") {
            core.show("members", household(member("Grethe", isActive = true), member("Signe", asks = "pin"), member("Jon")))
            core.show("together", """{"members":["grethe","signe"],"starter":"grethe","warning":""}""")
            "null"
        }
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        remote.down()
        assertEquals("Watch together", remote.focused)
        remote.ok()
        remote.awaitFocus("Grethe")
        compose.await("Choose at least two.")
        remote.ok()
        assertEquals("Grethe | Watches", remote.focused)
        remote.right()
        remote.ok()
        compose.await("The TV shows the pages of Grethe.")
        remote.down()
        remote.right()
        assertEquals("Start", remote.focused)
        remote.ok()
        compose.await("PIN of Signe")
        assertNull(core.last("together.start"))
        enterPin(3)
        remote.awaitFocus("Low Tide Radio")
        assertEquals("""{"members":[{"member":"grethe"},{"member":"signe","pin":"3333"}],"starter":"grethe"}""", core.last("together.start"))
    }

    @Test
    fun whoeverGoesBackWhileAGroupStartsStillGetsIt() {
        val tv = tvOf(member("Grethe"), member("Jon"))
        tv.core.answer("together.start") {
            tv.core.show("members", household(member("Grethe", isActive = true), member("Jon")))
            "null"
        }
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        remote.down()
        remote.ok()
        remote.awaitFocus("Grethe")
        remote.ok()
        remote.right()
        remote.ok()
        remote.down()
        remote.awaitFocus("Start")
        tv.core.isAnswering = false
        remote.ok()
        compose.mainClock.advanceTimeBy(700)
        compose.await("Your server is changing the member…")
        remote.back()
        remote.awaitFocus("Watch together")
        tv.core.isAnswering = true
        remote.awaitFocus("Low Tide Radio")
    }

    @Test
    fun whoeverGoesBackWhileAPinIsRefusedInAGroupIsNotAskedAgain() {
        val tv = tvOf(member("Grethe"), member("Jon"))
        tv.core.answer("together.start") { throw ClientFailure("Jon has a PIN now.", "pin_required", reason = "jon") }
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        remote.down()
        remote.ok()
        remote.awaitFocus("Grethe")
        remote.ok()
        remote.right()
        remote.ok()
        remote.down()
        remote.awaitFocus("Start")
        tv.core.isAnswering = false
        remote.ok()
        remote.back()
        remote.awaitFocus("Watch together")
        tv.core.isAnswering = true
        compose.await("Jon has a PIN now.")
        assertEquals("Watch together", remote.focused)
    }

    @Test
    fun aWrongPinInAGroupIsAskedForAgainWithTheReason() {
        val tv = tvOf(member("Grethe"), member("Signe", asks = "pin"))
        tv.core.answer("together.start") { throw ClientFailure("That PIN is incorrect. 4 attempts left.", "pin_wrong", reason = "signe") }
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Grethe")
        remote.down()
        remote.ok()
        remote.awaitFocus("Grethe")
        remote.ok()
        remote.right()
        remote.ok()
        remote.down()
        remote.awaitFocus("Start")
        remote.ok()
        enterPin(1)
        compose.await("That PIN is incorrect. 4 attempts left.")
        compose.await("PIN of Signe")
        remote.back()
        compose.await("Who watches together?")
    }

    @Test
    fun aMemberSetsAPinInTheSettingsAndThePickerAsksForIt() {
        val tv = tvOf(member("Grethe"), member("Jon"))
        val core = tv.core
        core.answer("members.setPin") {
            core.show("members", household(member("Grethe", isActive = true, hasPin = true), member("Jon")))
            "null"
        }
        core.answer("members.choose") {
            core.show("members", household(member("Grethe", asks = "pin"), member("Jon", isActive = true)))
            "null"
        }
        core.show("members", household(member("Grethe", isActive = true), member("Jon")))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.left()
        repeat(7) { remote.down() }
        assertEquals("Settings", remote.focused)
        remote.ok()
        remote.awaitFocus("Your PIN | Off")
        remote.ok()
        compose.await("Choose a PIN")
        enterPin(2)
        assertEquals("""{"pin":"2222"}""", core.last("members.setPin"))
        remote.awaitFocus("Your PIN | On")

        remote.left()
        remote.up()
        assertEquals("Who’s listening", remote.focused)
        remote.ok()
        remote.awaitFocus("Grethe")
        remote.right()
        remote.ok()
        remote.awaitFocus("Low Tide Radio")
        remote.left()
        repeat(6) { remote.down() }
        remote.ok()
        remote.awaitFocus("Jon")
        remote.left()
        assertEquals("Grethe | PIN", remote.focused)
        remote.ok()
        compose.await("PIN of Grethe")
    }

    @Test
    fun whoeverGoesBackWhileTheirPinIsSavedStaysInTheSettings() {
        val tv = tvOf(member("Grethe", isActive = true))
        tv.core.answer("members.setPin") {
            tv.core.show("members", household(member("Grethe", isActive = true, hasPin = true)))
            "null"
        }
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.go(Entry.Settings)
        remote.awaitFocus("Your PIN | Off")
        remote.ok()
        compose.await("Choose a PIN")
        tv.core.isAnswering = false
        enterPin(2)
        remote.back()
        remote.awaitFocus("Your PIN | Off")
        tv.core.isAnswering = true
        remote.awaitFocus("Your PIN | On")
    }

    @Test
    fun changingAPinAsksForThePresentOneFirst() {
        val tv = tvOf(member("Grethe", isActive = true, hasPin = true))
        tv.core.refuse("members.setPin", "The current PIN is incorrect. 4 attempts left.", "pin_wrong")
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.left()
        repeat(7) { remote.down() }
        remote.ok()
        remote.awaitFocus("Your PIN | On")
        remote.ok()
        compose.await("Your present PIN")
        enterPin(1)
        compose.await("Your new PIN")
        assertNull(tv.core.last("members.setPin"))
        repeat(4) { remote.up() }
        assertEquals("3", remote.focused)
        repeat(4) { remote.ok() }
        repeat(4) { remote.down() }
        remote.ok()
        compose.await("The current PIN is incorrect. 4 attempts left.")
        assertEquals("""{"pin":"3333","current":"1111"}""", tv.core.last("members.setPin"))
        compose.await("Your present PIN")
    }

    @Test
    fun removingAPinWithThePhoneLeadsBackToTheSettings() {
        val tv = tvOf(member("Grethe", isActive = true, hasPin = true))
        tv.core.show("members.pair", """{"state":"requesting"}""")
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.go(Entry.Settings)
        remote.awaitFocus("Your PIN | On")
        remote.ok()
        remote.awaitFocus("1")
        repeat(5) { remote.down() }
        assertEquals("Remove the PIN with your phone", remote.focused)
        remote.ok()
        remote.awaitFocus("Cancel")
        assertEquals("""members.pair {"member":"grethe","forgetPin":true}""", tv.core.following.last { it.startsWith("members.pair") })
        tv.core.show("members", household(member("Grethe", isActive = true)))
        tv.core.show("members.pair", """{"state":"completed","member":"grethe"}""")
        remote.awaitFocus("Your PIN | Off")
    }

    @Test
    fun aTvThatIsSwitchedOffWhileAPinIsRemovedAsksWhoIsThere() {
        val tv = tvOf(member("Grethe", isActive = true, hasPin = true))
        tv.core.show("members.pair", """{"state":"requesting"}""")
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.go(Entry.Settings)
        remote.awaitFocus("Your PIN | On")
        remote.ok()
        remote.awaitFocus("1")
        repeat(5) { remote.down() }
        remote.ok()
        remote.awaitFocus("Cancel")
        tv.core.show("members", household(member("Grethe", asks = "pin")))
        remote.awaitFocus("Cancel")
        remote.ok()
        remote.awaitFocus("Grethe | PIN")
    }

    /** The core ends every watch with a turn, and the same member can begin the next one. */
    @Test
    fun aNewTurnOfTheSameMemberReadsTheirPagesAgain() {
        val tv = tvOf(member("Grethe", isActive = true))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        val read = { tv.core.followed.count { it == "activity.notPlayed" } }
        assertEquals(1, read())
        compose.waitUntil("the end of the turn is listened for", 10_000) { "live {}" in tv.core.following }
        tv.core.end("live", "member_changed")
        compose.waitUntil("the start page is read again", 10_000) {
            shadowOf(Looper.getMainLooper()).idleFor(Duration.ofMillis(100))
            // Compose learns of a change outside a page from a message, which Robolectric can have dropped with an earlier test.
            Snapshot.sendApplyNotifications()
            read() > 1
        }
        remote.awaitFocus("Low Tide Radio")
    }

    @Test
    fun signingOutAsksFirstAndBackLeavesEverythingAsItIs() {
        val tv = tvOf(member("Grethe", isActive = true), member("Jon"))
        val core = tv.core
        core.answer("members.signOut") {
            core.show("members", household(member("Jon")))
            "null"
        }
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.left()
        repeat(7) { remote.down() }
        remote.ok()
        remote.awaitFocus("Your PIN")
        remote.down()
        assertEquals("Sign Grethe out of this TV", remote.focused)
        remote.ok()
        compose.await("Sign Grethe out of this TV?")
        remote.awaitFocus("Not now")
        remote.ok()
        remote.awaitFocus("Sign Grethe out of this TV")
        assertNull(core.last("members.signOut"))
        remote.ok()
        remote.awaitFocus("Not now")
        remote.right()
        remote.ok()
        remote.awaitFocus("Jon")
        assertEquals("""{"member":"grethe"}""", core.last("members.signOut"))
        compose.onNodeWithText("Who’s listening?").assertIsDisplayed()
    }

    @Test
    fun backFromThePickerLeadsToTheRailWhereItWasOpened() {
        val tv = tvOf(member("Grethe", isActive = true), member("Jon"))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.left()
        repeat(6) { remote.down() }
        remote.ok()
        remote.awaitFocus("Grethe")
        remote.back()
        remote.awaitFocus("Who’s listening")
        assertNull(tv.core.last("members.choose"))
        remote.right()
        assertTrue(remote.focused.startsWith("Low Tide Radio"))
    }

    @Test
    fun theNextMemberSeesNothingOfTheOneBefore() {
        val tv = tvOf(member("Grethe", isActive = true), member("Jon"))
        compose.setContent { tv.OnTv() }
        remote.awaitFocus("Low Tide Radio")
        remote.ok()
        remote.awaitFocus("Play")
        remote.left()
        repeat(6) { remote.down() }
        remote.ok()
        remote.awaitFocus("Grethe")
        remote.right()
        remote.ok()
        remote.awaitFocus("Low Tide Radio")
        remote.back()
        assertEquals("Music", remote.focused)
        assertEquals("the start page read by each of them", 2, tv.core.followed.count { it == "activity.notPlayed" })
    }
}
