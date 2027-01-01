package app.baander.notifications

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isToggleable
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToIndex
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.hold
import app.baander.listening.SampleListening
import app.baander.notifications.SampleNotifications.Companion.KINDS_NOT_LOADED
import app.baander.notifications.SampleNotifications.Companion.NOT_CHANGED
import app.baander.notifications.SampleNotifications.Companion.NOT_LOADED
import app.baander.notifications.SampleNotifications.Companion.PUSH_NOTE
import app.baander.notifications.SampleNotifications.Companion.failed
import app.baander.press
import app.baander.readingOrder
import java.util.TimeZone
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The notifications to a member, what they lead to, and the choice of their kinds. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class NotificationsFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core
    private val sample = SampleNotifications(core)

    @Before
    fun fillTheLibrary() {
        TimeZone.setDefault(TimeZone.getTimeZone("Europe/Copenhagen"))
        SampleListening(core).into(app)
        sample.serve()
    }

    private fun openSettings() {
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.press("Settings")
        compose.await("Appearance")
    }

    private fun open() {
        openSettings()
        compose.press("Notifications")
        compose.await("Choose notifications")
        compose.awaitGone("Appearance")
    }

    private fun openKinds() {
        openSettings()
        compose.press("Choose notifications")
        compose.awaitGone("Appearance")
    }

    private fun back() = compose.press("Back")
    private fun has(text: String) = compose.onAllNodes(hasText(text)).fetchSemanticsNodes().isNotEmpty()
    private fun rowOf(text: String) = compose.onNode(hasText(text) and hasClickAction())
    private fun isUnread(text: String) = compose.onAllNodes(hasText(text) and hasText("Unread", substring = true)).fetchSemanticsNodes().isNotEmpty()
    private fun calls(name: String) = core.calls.filter { it.startsWith("$name ") }.map { it.substringAfter(' ') }
    private fun about(id: String) = """{"publicId":"$id"}"""

    @Test
    fun theSettingsSayHowManyNotificationsAreUnread() {
        openSettings()
        compose.await("2 unread")
        rowOf("Notifications").assertTextContains("2 unread")

        sample.change { listOf(SampleNotifications.Notification("new", "Harbour Talk", "Ropes", "2026-12-29T09:00:00+00:00")) + it }
        compose.await("3 unread")
        sample.change { all -> all.map { it.copy(isRead = true) } }
        compose.awaitGone("3 unread")
        assertFalse(compose.onAllNodes(hasText("unread", substring = true)).fetchSemanticsNodes().isNotEmpty())
        rowOf("Notifications").assertIsDisplayed()
    }

    @Test
    fun aNotificationAboutAnEpisodeOpensItAndIsRead() {
        open()
        compose.await("The winter that the bay froze")
        assertTrue(isUnread("Harbour Talk"))
        compose.press("Harbour Talk")
        compose.await("This episode has no notes.")
        assertEquals(listOf(about("froze")), calls("notifications.markRead"))

        back()
        compose.await("Mark all as read")
        assertFalse(isUnread("Harbour Talk"))
        back()
        compose.await("1 unread")
    }

    @Test
    fun aNotificationAboutSeveralEpisodesOpensTheirShow() {
        open()
        compose.press("Atlas of Small Inventions")
        compose.await("Not reached since 24 December")
        compose.await("Tell me about new episodes")
        assertEquals("It was read before.", emptyList<String>(), calls("notifications.markRead"))
    }

    @Test
    fun anInvitationSaysWherePartiesOpenAndIsReadWithAPress() {
        open()
        compose.await("Party invitation")
        rowOf("Party invitation").assertTextContains("Parties open in the web app and the desktop app.")
        assertEquals(1, compose.onAllNodes(hasText("Parties open in the web app and the desktop app.")).fetchSemanticsNodes().size)
        compose.press("Party invitation")
        compose.waitUntil { !isUnread("Party invitation") }
        assertEquals(listOf(about("invited")), calls("notifications.markRead"))
        compose.onNodeWithText("Choose notifications").assertIsDisplayed()
    }

    @Test
    fun aNotificationThatLeadsNowhereIsReadWithAPressAndOpensNothing() {
        sample.change { all -> all.map { if (it.id == "scan") it.copy(isRead = false) else it } }
        open()
        compose.press("Library scan completed")
        compose.waitUntil { !isUnread("Library scan completed") }
        compose.press("Library scan completed")
        assertEquals(listOf(about("scan")), calls("notifications.markRead"))
        compose.onNodeWithText("Choose notifications").assertIsDisplayed()
    }

    @Test
    fun aNotificationIsMarkedAsReadAndDeletedFromItsMenu() {
        open()
        compose.hold("Harbour Talk")
        compose.press("Mark as read")
        compose.waitUntil { !isUnread("Harbour Talk") }
        assertEquals(listOf(about("froze")), calls("notifications.markRead"))

        compose.hold("Harbour Talk")
        compose.await("Delete")
        assertFalse("It is read.", has("Mark as read"))
        compose.press("Delete")
        compose.awaitGone("The winter that the bay froze")
        assertEquals(listOf(about("froze")), calls("notifications.delete"))
        assertTrue(has("Party invitation"))
    }

    @Test
    fun allNotificationsAreMarkedAsReadAtOnceAndTheButtonGoes() {
        open()
        compose.press("Mark all as read")
        compose.awaitGone("Mark all as read")
        assertEquals(listOf("{}"), calls("notifications.markAllRead"))
        assertFalse(isUnread("Harbour Talk") || isUnread("Party invitation"))
        assertEquals(0, sample.unread)
        back()
        compose.await("Appearance")
        assertFalse(compose.onAllNodes(hasText("unread", substring = true)).fetchSemanticsNodes().isNotEmpty())
    }

    @Test
    fun whatTheServerRefusesIsToldAndChangesNothing() {
        core.refuse("notifications.markRead", "Could not mark notification as read. Try again.")
        core.refuse("notifications.delete", "Could not delete the notification.")
        open()
        compose.press("Party invitation")
        compose.await("Could not mark notification as read. Try again.")
        assertTrue(isUnread("Party invitation"))
        compose.hold("Party invitation")
        compose.press("Delete")
        compose.await("Could not delete the notification.")
        assertTrue(has("Party invitation"))
    }

    @Test
    fun aScreenReaderHearsAWholeNotificationWithItsTimeAndThatItIsUnread() {
        open()
        compose.await("Library scan completed")
        val order = compose.readingOrder()
        val places = listOf("Back", "Notifications", "Choose notifications", "Mark all as read", "Harbour Talk", "Party invitation", "Atlas of Small Inventions", "Library scan completed")
            .map { words -> order.indexOfFirst { it.startsWith(words) } }
        assertEquals("$order", places.sorted(), places)
        assertTrue("$order", -1 !in places)
        val notification = order.first { it.startsWith("Harbour Talk") }
        assertTrue(notification, notification.startsWith("Harbour Talk, The winter that the bay froze, Unread · Dec 28, 2026"))
        assertTrue(notification, "6:03" in notification)
        val read = order.first { it.startsWith("Library scan completed") }
        assertFalse(read, "Unread" in read)
        assertTrue(read, "so 12 PDF files were left out., Dec 24, 2026" in read)
    }

    @Test
    fun olderNotificationsComeWhenSomebodyScrollsToThem() {
        sample.addOld(120)
        open()
        compose.await("Party invitation")
        val parts = { core.calls.count { it == "notifications.list more" } }
        assertEquals(0, parts())
        // The head stands above the notifications.
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(1 + 45)
        compose.await("Old notification 41")
        assertEquals(1, parts())
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(1 + 95)
        compose.await("Old notification 91")
        assertEquals(2, parts())
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(125)
        compose.onNodeWithText("Old notification 120").assertIsDisplayed()
        assertEquals("There are no more.", 2, parts())
    }

    @Test
    fun aPartThatDoesNotComeIsAskedForAgain() {
        sample.addOld(60)
        val whole = { asked: Int -> """"rows":[${(1..asked).joinToString { """{"publicId":"m$it","title":"Notification $it","isRead":true}""" }}],"total":$asked""" }
        var isBroken = true
        core.serve("notifications.list") { asked ->
            when {
                "parts" !in asked -> """{${whole(50)},"complete":false}"""
                isBroken -> """{${whole(50)},"complete":false,"moreFailure":{"message":"Could not load more notifications.","code":""}}"""
                else -> """{${whole(60)},"complete":true}"""
            }
        }
        open()
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(1 + 45)
        compose.await("Could not load more notifications.")
        compose.onNodeWithText("Notification 45").assertIsDisplayed()
        isBroken = false
        compose.press("Try again")
        compose.awaitGone("Could not load more notifications.")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(60)
        compose.onNodeWithText("Notification 60").assertIsDisplayed()
    }

    @Test
    fun theListFollowsWhatComesAndGoesElsewhere() {
        open()
        compose.await("Party invitation")
        sample.change { listOf(SampleNotifications.Notification("new", "Atlas of Small Inventions", "The safety pin", "2026-12-29T09:00:00+00:00", "podcastShow", "atlas")) + it }
        compose.await("The safety pin")
        compose.onNodeWithText("The safety pin").assertIsDisplayed()
        sample.change { all -> all.filter { it.id != "invited" } }
        compose.awaitGone("Party invitation")
        sample.change { all -> all.map { it.copy(isRead = true) } }
        compose.awaitGone("Mark all as read")
        sample.change { emptyList() }
        compose.await("No notifications")
    }

    @Test
    fun aListWithoutNotificationsSaysSoOnceItHasBeenRead() {
        sample.change { emptyList() }
        openSettings()
        core.isAnswering = false
        compose.press("Notifications")
        compose.awaitGone("Appearance")
        compose.onNodeWithText("Choose notifications").assertIsDisplayed()
        assertFalse(has("No notifications"))
        core.isAnswering = true
        compose.await("No notifications")
        assertFalse(has("Mark all as read"))
    }

    @Test
    fun aListThatCannotBeReadSaysWhyAndKeepsTheWayToTheKinds() {
        core.serve("notifications.list") { failed(NOT_LOADED) }
        open()
        compose.await(NOT_LOADED)
        assertFalse(has("No notifications"))
        compose.onNodeWithText("Choose notifications").assertIsDisplayed()
        sample.serve()
        compose.press("Try again")
        assertTrue("notifications.list retry" in core.calls)
        core.changed()
        compose.await("Harbour Talk")
        compose.awaitGone(NOT_LOADED)
    }

    @Test
    fun whatWasReadStaysWhenItCannotBeReadAgain() {
        open()
        compose.await("Harbour Talk")
        core.serve("notifications.list") { failed(NOT_LOADED) }
        core.changed()
        compose.await(NOT_LOADED)
        compose.onNodeWithText("Harbour Talk").assertIsDisplayed()
    }

    private fun switchOf(name: String) = compose.onNodeWithContentDescription(name).performScrollTo()
    private fun chosen(kind: String, channel: String, isOn: Boolean) = """{"kind":"$kind","channel":"$channel","isOn":$isOn}"""

    @Test
    fun theKindsAreChosenFromTheListAndFromTheSettings() {
        open()
        compose.press("Choose notifications")
        compose.await("New episodes")
        compose.onNodeWithText(PUSH_NOTE).assertIsDisplayed()
        compose.onNodeWithText("When somebody invites you to a party or lets you in.").assertIsDisplayed()
        switchOf("In the app, New episodes").assertIsOn()
        switchOf("Email, New episodes").assertIsOff()
        switchOf("Push, Invitations").assertIsOn().performClick().assertIsOff()
        assertEquals(listOf(chosen("party", "push", false)), calls("notifications.setKind"))
        switchOf("Email, Security").assertIsOn()
        compose.onNodeWithContentDescription("In the app, Security").assertDoesNotExist()

        repeat(2) { back() }
        compose.await("Appearance")
        compose.press("Choose notifications")
        compose.await("New episodes")
        switchOf("Push, Invitations").assertIsOff()
        switchOf("Push, New episodes").assertIsOn()
    }

    @Test
    fun withoutPushNothingSpeaksOfIt() {
        sample.offered = setOf("in_app", "email")
        openKinds()
        compose.await("New episodes")
        assertFalse(compose.onAllNodes(hasText("Push", substring = true)).fetchSemanticsNodes().isNotEmpty())
        assertEquals(7, compose.onAllNodes(isToggleable()).fetchSemanticsNodes().size)
    }

    @Test
    fun aChoiceEndsAsTheLastOfQuickPressesLeftIt() {
        openKinds()
        compose.await("New episodes")
        // The server has yet to answer.
        core.isAnswering = false
        switchOf("Push, New episodes").performClick().assertIsOff()
        switchOf("Push, New episodes").performClick().assertIsOn()
        switchOf("Email, New episodes").performClick().assertIsOn()
        assertEquals(
            listOf(chosen("podcasts", "push", false), chosen("podcasts", "push", true), chosen("podcasts", "email", true)),
            calls("notifications.setKind"),
        )
        core.isAnswering = true
        compose.waitForIdle()
        for (channel in listOf("Push", "Email")) switchOf("$channel, New episodes").assertIsOn()
        assertTrue(sample.isOn("podcasts", "push") && sample.isOn("podcasts", "email"))

        // Another device has changed it since.
        sample.choose("podcasts", "push", isOn = false)
        compose.waitForIdle()
        switchOf("Push, New episodes").assertIsOff()
    }

    @Test
    fun aChoiceThatTheServerRefusesGoesBack() {
        core.refuse("notifications.setKind", NOT_CHANGED)
        openKinds()
        compose.await("New episodes")
        core.isAnswering = false
        switchOf("In the app, Library scans").performClick().assertIsOff()
        core.isAnswering = true
        compose.await(NOT_CHANGED)
        switchOf("In the app, Library scans").assertIsOn()
    }

    @Test
    fun kindsThatCannotBeReadSaySoAndAreReadAgain() {
        core.serve("notifications.kinds") { failed(KINDS_NOT_LOADED) }
        openKinds()
        compose.await(KINDS_NOT_LOADED)
        sample.serve()
        core.changed()
        compose.await("New episodes")
        compose.awaitGone(KINDS_NOT_LOADED)
    }
}
