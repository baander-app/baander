package app.baander

import android.content.pm.PackageManager
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.core.perform
import app.baander.platform.TestServer
import app.baander.platform.json
import kotlinx.coroutines.runBlocking
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assume.assumeFalse
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** The app itself with the real client core, against the server inside the test. */
@RunWith(AndroidJUnit4::class)
class SignInFlowTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    @get:Rule
    val server = TestServer()

    private val app = ApplicationProvider.getApplicationContext<BaanderApplication>()
    private val isTv = app.packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK)

    @Before
    fun beginLikeANewApp() {
        assumeFalse("The pages for a TV do not exist yet.", isTv)
        app.forgetServer()
    }

    /** A test that was skipped counts as failed when this is skipped as well. */
    @After
    fun leaveNothingBehind() {
        if (!isTv) app.forgetServer()
    }

    private fun press(text: String) = compose.onNode(hasText(text) and hasClickAction()).performClick()

    @Test
    fun aPersonSignsInWithACodeAndTurningTheDeviceChangesNothing() {
        val logins = mutableListOf<String>()
        server.respond = { request ->
            val body = request.body?.utf8().orEmpty()
            if (request.url.encodedPath == "/api/auth/login") logins += body
            when {
                request.url.encodedPath != "/api/auth/login" -> null
                "totpCode" !in body -> json("""{"error":{"code":"AUTH_TOTP_REQUIRED","message":"A code is required."}}""", 401)
                "111222" !in body -> json("""{"error":{"code":"AUTH_INVALID_CREDENTIALS","message":"Invalid credentials."}}""", 401)
                else -> null
            }
        }
        ActivityScenario.launch(MainActivity::class.java).use { activity ->
            compose.waitUntil(20_000) { compose.isShown("Your servers") || compose.isShown("Find your server") }
            if (compose.isShown("Find your server")) press("Type an address instead")
            compose.await("Connect")
            compose.onNode(hasSetTextAction()).performTextInput(server.address)
            press("Connect")
            compose.await("Password")
            compose.onNodeWithText("This address works only in your home network.", substring = true).assertIsDisplayed()

            compose.onNodeWithText("Email").performTextInput("anna@baander.app")
            compose.onNodeWithText("Password").performTextInput("secret123")
            activity.recreate()
            compose.await("Password")
            press("Sign in")
            compose.await("Enter the code")

            val field = compose.onNodeWithContentDescription("Code")
            field.performTextInput("482193")
            press("Continue")
            compose.await("That code was not accepted. Wait for the next code and try again.")
            field.performTextInput("111222")
            activity.recreate()
            compose.await("Enter the code")
            press("Continue")

            compose.waitUntil(20_000) { compose.onAllNodes(hasContentDescription("Settings")).fetchSemanticsNodes().isNotEmpty() }
            assertEquals(3, logins.size)
            activity.recreate()
            compose.onNodeWithContentDescription("Settings").performClick()
            compose.await("Sign out")
            assertEquals("the sign-ins after turning the device", 3, logins.size)

            press("Sign out")
            compose.await("Password")
        }
    }
}

fun BaanderApplication.forgetServer() = runBlocking {
    core.perform("session.logout")
    core.perform("server.set", "address" to "")
}

fun ComposeTestRule.isShown(text: String) = onAllNodes(hasText(text)).fetchSemanticsNodes(atLeastOneRootRequired = false).isNotEmpty()

fun ComposeTestRule.await(text: String) = waitUntil("\"$text\" is shown", 20_000) { isShown(text) }
