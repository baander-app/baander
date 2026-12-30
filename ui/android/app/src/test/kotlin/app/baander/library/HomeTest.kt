package app.baander.library

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.lifecycle.Lifecycle
import app.baander.GRETHE
import app.baander.PUBLIC_SERVER
import app.baander.TestApp
import app.baander.session
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

/** Where a person lands after the sign-in, and what stands there when something is in the way. */
@RunWith(RobolectricTestRunner::class)
class HomeTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core

    private fun open(account: String = GRETHE) {
        core.show("session", session(PUBLIC_SERVER, account))
        compose.setContent { app.Content() }
    }

    private fun await(text: String) = compose.waitUntil(10_000) { compose.onAllNodes(hasText(text)).fetchSemanticsNodes().isNotEmpty() }

    @Test
    fun theAppOpensAtTheFirstKindOfMediaThatTheAccountCanSee() {
        core.show("library.mediaTypes", """{"value":{"types":["music","movies","tv"],"filled":["tv","movies"]}}""")
        open()
        // The sidebar lists the sections of the kind that is open.
        await("All movies")
        compose.onNodeWithText("Shows").assertDoesNotExist()
    }

    @Test
    fun anAccountWithoutALibraryHearsWhomToAsk() {
        core.show("library.mediaTypes", """{"value":{"types":["music","movies","tv"],"filled":["concerts"]}}""")
        open()
        await("Nothing to play yet")
        compose.onNodeWithText("Check again").performClick()
        compose.waitForIdle()
        assertEquals(listOf("library.mediaTypes retry", "library.libraries retry"), core.calls.takeLast(2))
        compose.onNodeWithText("Settings").performClick()
        await("Sign out")
    }

    @Test
    fun withoutTheServerThePageOffersToTryAgainAndAnotherServer() {
        core.show("library.libraries", """{"rows":[],"failure":{"message":"The server cannot be reached.","code":"server_unreachable"}}""")
        app.allowNetwork()
        open()
        await("The server cannot be reached.")
        compose.onNodeWithText("Try again").performClick()
        compose.waitForIdle()
        assertEquals(listOf("library.mediaTypes retry", "library.libraries retry"), core.calls.takeLast(2))
        compose.onNodeWithText("Another server").performClick()
        await("Or type an address")
    }

    @Test
    fun anAccountWithAnUnconfirmedAddressGetsItsPageAndNoRowOfFailures() {
        val waiting = """{"id":"user_1","name":"Grethe","email":"grethe@baander.app","awaitsVerification":true}"""
        core.show("library.libraries", """{"rows":[],"failure":{"message":"Verify your email address first."}}""")
        core.answer("session.resendVerificationEmail") { """{"message":"A new link is on its way."}""" }
        open(waiting)
        await("Verify your email address")
        compose.onNodeWithText("Verify your email address first.").assertDoesNotExist()
        compose.onNodeWithText("grethe@baander.app", substring = true).assertIsDisplayed()

        compose.onNodeWithText("Send the email again").performClick()
        await("A new link is on its way.")
        compose.onNodeWithText("Check again").performClick()
        await("Your address is not verified yet. Open the link in the email, then check again.")

        // The link was opened in a browser in the meantime.
        core.answer("session.refresh") {
            core.show("session", session(PUBLIC_SERVER, GRETHE))
            "null"
        }
        core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":["music"]}}""")
        with(compose.activityRule.scenario) {
            moveToState(Lifecycle.State.CREATED)
            moveToState(Lifecycle.State.RESUMED)
        }
        await("Music")
    }
}
