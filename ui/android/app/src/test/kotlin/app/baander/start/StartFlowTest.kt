package app.baander.start

import android.os.Bundle
import android.os.Parcel
import androidx.activity.ComponentActivity
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTextReplacement
import androidx.lifecycle.Lifecycle
import androidx.test.espresso.Espresso
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.HOME_NOTICE
import app.baander.HOME_SERVER
import app.baander.GRETHE
import app.baander.PUBLIC_SERVER
import app.baander.TestApp
import app.baander.client.KeyStoreState
import app.baander.homeServer
import app.baander.session
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

/** The first start, the way to a server and the sign-in, on Android 17 and on a fake client core. */
@RunWith(RobolectricTestRunner::class)
class StartFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private var app by mutableStateOf(TestApp())
    private val core get() = app.core

    /** Another number gives the pages a new beginning, as turning the device does. The models stay. */
    private var turned by mutableStateOf(0)

    private fun open() = compose.setContent { key(app, turned) { app.Content() } }

    private fun await(text: String) = compose.waitUntil(10_000) { compose.onAllNodes(hasText(text)).fetchSemanticsNodes().isNotEmpty() }
    private fun press(text: String) = compose.onNodeWithText(text).performScrollTo().performClick()
    private fun assertGone(text: String) = compose.onNodeWithText(text).assertDoesNotExist()

    private fun leaveAndReturn() = with(compose.activityRule.scenario) {
        moveToState(Lifecycle.State.CREATED)
        moveToState(Lifecycle.State.RESUMED)
    }

    private fun connectTo(address: String) {
        await("Connect")
        compose.onNode(hasSetTextAction()).performTextReplacement(address)
        compose.onNodeWithText("Connect").performClick()
    }

    private fun signIn() {
        await("Password")
        compose.onNodeWithText("Email").performTextReplacement("grethe@baander.app")
        compose.onNodeWithText("Password").performTextInput("correct horse")
        compose.onNode(hasText("Sign in") and isButton).performClick()
    }

    private val isButton = SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.Button)

    private fun acceptSignIn() = core.answer("session.login") {
        core.show("session", session(PUBLIC_SERVER, GRETHE))
        """{"message":""}"""
    }

    @Test
    fun theFirstStartSaysWhatTheNetworkIsForBeforeAndroidAsks() {
        app.allowsNetwork = true
        core.show("servers.nearby", """{"servers":[{"name":"Living room server","url":"$HOME_SERVER"}]}""")
        core.answer("server.check") { homeServer("Living room server") }
        open()
        await("Find your server")
        assertEquals(emptyList<String>(), app.asked)

        press("Continue")
        await("Living room server")
        assertEquals(listOf("android.permission.ACCESS_LOCAL_NETWORK"), app.asked)
        compose.onNodeWithText("Found in this network").assertIsDisplayed()

        press("Living room server")
        await("Password")
        assertEquals("""{"address":"$HOME_SERVER","resolved":["192.168.1.20"]}""", core.last("server.check"))
        assertEquals("""{"address":"$HOME_SERVER"}""", core.last("server.set"))
        compose.onNodeWithText("Living room server\n$HOME_SERVER").assertIsDisplayed()
    }

    @Test
    fun withoutThePermissionAHomeAddressNamesItAndAPublicOneConnects() {
        app.refuseNetwork()
        open()
        await("Find your server")
        press("Type an address instead")
        connectTo(HOME_SERVER)
        await("Bånder may not use your home network")
        assertNull(core.last("server.check"))
        assertEquals("Android was asked by the page that names the permission", emptyList<String>(), app.asked)

        press("Another server")
        connectTo(PUBLIC_SERVER)
        await("Password")
        assertEquals("""{"address":"$PUBLIC_SERVER"}""", core.last("server.set"))
    }

    @Test
    fun thePageAboutThePermissionGoesOnWhenThePersonHasAllowedItInAndroidsSettings() {
        app.refuseNetwork()
        core.answer("server.check") { homeServer() }
        open()
        await("Find your server")
        press("Type an address instead")
        connectTo(HOME_SERVER)
        await("Open settings")

        app.allowNetwork()
        leaveAndReturn()
        await("Password")
        assertEquals("""{"address":"$HOME_SERVER"}""", core.last("server.set"))
    }

    @Test
    fun aPublicNameThatLeadsHomeAsksForThePermission() {
        app.hosts["music.baander.app"] = "192.168.1.20"
        app.allowsNetwork = true
        open()
        await("Find your server")
        press("Type an address instead")
        connectTo(PUBLIC_SERVER)
        await("Password")
        assertEquals(listOf("android.permission.ACCESS_LOCAL_NETWORK"), app.asked)
        assertEquals("""{"address":"$PUBLIC_SERVER","resolved":["192.168.1.20"]}""", core.last("server.check"))
    }

    @Test
    fun turningTheDeviceWhileAndroidAsksDoesNotAskTwice() {
        app.allowsNetwork = null
        open()
        await("Find your server")
        press("Continue")
        compose.waitForIdle()
        turned++
        compose.waitForIdle()
        assertEquals(listOf("android.permission.ACCESS_LOCAL_NETWORK"), app.asked)
    }

    @Test
    fun anAddressWithoutAServerFailsBeforeTheSignIn() {
        app.allowNetwork()
        core.refuse("server.check", "There is no Bånder server at this address.", "no_baander_server")
        open()
        connectTo("https://baander.app")
        await("There is no Bånder server at this address.")
        assertGone("Password")
        assertNull(core.last("server.set"))
        // The address is still there to be corrected.
        compose.onNode(hasSetTextAction()).assert(hasText("https://baander.app"))
    }

    @Test
    fun aNameWithOtherLettersReachesTheCoreInItsAsciiForm() {
        app.allowNetwork()
        app.hosts["xn--musik-zua.baander.app"] = "203.0.113.5"
        open()
        connectTo("https://musikø.baander.app:8443")
        await("Password")
        assertEquals("""{"address":"https://xn--musik-zua.baander.app:8443/","resolved":["203.0.113.5"]}""", core.last("server.check"))
    }

    @Test
    fun aPasswordIsNotOfferedToAnotherServer() {
        app.allowNetwork()
        core.show("session", session(HOME_SERVER))
        open()
        await("Password")
        compose.onNodeWithText("Password").performTextInput("correct horse")
        press("Another server")
        connectTo(PUBLIC_SERVER)
        await("Password")
        assertEquals("", app.start.password.text.toString())
    }

    @Test
    fun aHomeAddressIsMentionedOnlyAtTheFirstConnection() {
        app.allowNetwork()
        core.answer("server.check") { homeServer() }
        open()
        connectTo(HOME_SERVER)
        await(HOME_NOTICE)

        core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":["music"]}}""")
        core.show("session", session(HOME_SERVER, GRETHE))
        await("Music")
        val checks = core.calls.count { it.startsWith("server.check") }
        core.show("session", session(HOME_SERVER))
        await("Password")
        compose.waitUntil(10_000) { core.calls.count { it.startsWith("server.check") } > checks }
        compose.waitForIdle()
        assertGone(HOME_NOTICE)
    }

    @Test
    fun aPublicAddressWithoutEncryptionIsMentionedBeforeEachSignIn() {
        app.allowNetwork()
        core.answer("server.check") { """{"address":"http://203.0.113.5","name":"","localNetwork":false,"encrypted":false,"notice":"The connection is not encrypted.","noticeAbout":"encryption"}""" }
        core.show("session", session("http://203.0.113.5"))
        open()
        await("The connection is not encrypted.")

        press("Another server")
        connectTo("http://203.0.113.5")
        await("The connection is not encrypted.")
    }

    @Test
    fun anotherNameThatLeadsHomeWithoutEncryptionIsMentionedEachTimeToo() {
        app.allowNetwork()
        val named = "http://music.baander.app"
        core.answer("server.check") { """{"address":"$named","name":"","localNetwork":true,"encrypted":false,"notice":"The connection is not encrypted.","noticeAbout":"encryption"}""" }
        core.show("session", session(named))
        open()
        await("The connection is not encrypted.")
    }

    /** Anybody in the network can answer the search with a name that looks like another server. */
    @Test
    fun thePageThatAsksForThePasswordShowsTheAddressBesideTheAnnouncedName() {
        core.answer("server.check") { """{"address":"https://elsewhere.baander.app","name":"$PUBLIC_SERVER","localNetwork":false,"encrypted":true,"notice":""}""" }
        core.show("session", session("https://elsewhere.baander.app"))
        open()
        await("$PUBLIC_SERVER\nhttps://elsewhere.baander.app")
    }

    @Test
    fun aWrongCodeKeepsTheAddressAndThePage() {
        core.show("session", session(PUBLIC_SERVER))
        core.refuse("session.login", "Enter the code of your authenticator app.", "AUTH_TOTP_REQUIRED", 401)
        open()
        signIn()
        await("Enter the code")
        assertEquals("""{"email":"grethe@baander.app","password":"correct horse"}""", core.last("session.login"))
        compose.onNodeWithText("Continue").assertIsNotEnabled()

        core.refuse("session.login", "That code was not accepted. Wait for the next code and try again.", "AUTH_INVALID_CREDENTIALS", 401)
        compose.onNodeWithContentDescription("Code").performTextInput("482 193")
        press("Continue")
        await("That code was not accepted. Wait for the next code and try again.")
        assertEquals("""{"email":"grethe@baander.app","password":"correct horse","secondFactor":"482193"}""", core.last("session.login"))
        compose.onNodeWithText("Enter the code").assertIsDisplayed()
        assertNull(core.last("server.set"))

        acceptSignIn()
        compose.onNodeWithContentDescription("Code").performTextInput("111222")
        press("Continue")
        compose.waitUntil(10_000) { app.start.session?.signedIn == true }
        assertEquals("", "${app.start.password.text}${app.start.code.text}")
    }

    @Test
    fun aRefusedSignInKeepsWhatWasTyped() {
        core.show("session", session(PUBLIC_SERVER))
        core.refuse("session.login", "The email or password is wrong.", "AUTH_INVALID_CREDENTIALS", 401)
        open()
        signIn()
        await("The email or password is wrong.")
        assertEquals("grethe@baander.app", app.start.email.text.toString())
        assertEquals("correct horse", app.start.password.text.toString())
    }

    @Test
    fun anAccountWithoutAPasswordReadsWhereItCanSignIn() {
        core.show("session", session(PUBLIC_SERVER))
        open()
        await("An account that signs in with a passkey only can use the web app, and not yet this app.")
    }

    @Test
    fun whatEndedTheLastSignInStandsOnThePage() {
        core.show("session", session(PUBLIC_SERVER, failure = "Your session has expired. Sign in again."))
        open()
        await("Your session has expired. Sign in again.")
        core.refuse("session.login", "Enter the code of your authenticator app.", "AUTH_TOTP_REQUIRED", 401)
        signIn()
        await("Enter the code")
        Espresso.pressBack()
        await("Password")
        assertGone("Your session has expired. Sign in again.")
    }

    @Test
    fun theEmailOutlivesTheAppAndThePasswordAndTheCodeDoNot() {
        core.show("session", session(PUBLIC_SERVER))
        core.refuse("session.login", "Enter the code of your authenticator app.", "AUTH_TOTP_REQUIRED", 401)
        open()
        signIn()
        await("Enter the code")
        compose.onNodeWithContentDescription("Code").performTextInput("482193")

        // Everything that Android keeps, the state of the activity's views among it.
        compose.runOnIdle {
            val ofTheActivity = Bundle().also { InstrumentationRegistry.getInstrumentation().callActivityOnSaveInstanceState(compose.activity, it) }
            val all = Parcel.obtain().apply {
                writeBundle(ofTheActivity)
                writeBundle(app.keptByAndroid())
            }.marshall()
            val texts = String(all, Charsets.UTF_16LE) + String(all.copyOfRange(1, all.size), Charsets.UTF_16LE) + String(all, Charsets.UTF_8)
            assertTrue("grethe@baander.app" in texts)
            assertFalse("correct horse" in texts)
            assertFalse("482193" in texts)
        }

        val later = app.reopened()
        later.core.show("session", session(PUBLIC_SERVER))
        app = later
        leaveAndReturn()
        await("Password")
        assertGone("Enter the code")
        assertEquals("grethe@baander.app", later.start.email.text.toString())
        assertEquals("", later.start.password.text.toString())
    }

    @Test
    fun aDeviceThatCannotKeepAKeySaysSoAtOnce() {
        app.allowNetwork()
        app.keyStore = KeyStoreState("test", "This device cannot keep the key of a sign-in.", usable = false)
        open()
        await("Nobody can sign in on this device")
        assertGone("Connect")
    }
}
