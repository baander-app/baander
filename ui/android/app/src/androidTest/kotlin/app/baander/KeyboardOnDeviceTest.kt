package app.baander

import android.view.KeyEvent
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.lifecycle.Lifecycle
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.platform.TestServer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assume.assumeFalse
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** Keys that go through Android and the activity, which the tests on this computer do not have. */
@RunWith(AndroidJUnit4::class)
class KeyboardOnDeviceTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    @get:Rule
    val server = TestServer()

    private val app = ApplicationProvider.getApplicationContext<BaanderApplication>()

    @Before
    fun beginLikeANewApp() {
        assumeFalse("On a TV members sign in with a code.", app.isTv)
        app.forgetServer()
    }

    @After
    fun leaveNothingBehind() {
        if (!app.isTv) app.forgetServer()
    }

    private fun press(text: String) = compose.onNode(hasText(text) and hasClickAction()).performClick()
    private fun key(code: Int) = InstrumentationRegistry.getInstrumentation().sendKeyDownUpSync(code)
    private fun awaitButton(name: String) =
        compose.waitUntil(name, 20_000) { compose.onAllNodes(hasContentDescription(name)).fetchSemanticsNodes().isNotEmpty() }

    @Test
    fun escapeGoesBackAndNeverOutOfTheApp() {
        ActivityScenario.launch(MainActivity::class.java).use { activity ->
            compose.waitUntil(20_000) { compose.isShown("Your servers") || compose.isShown("Find your server") }
            if (compose.isShown("Find your server")) press("Type an address instead")
            compose.await("Connect")
            compose.onNode(hasSetTextAction()).performTextInput(server.address)
            press("Connect")
            compose.await("Password")
            compose.onNodeWithText("Email").performTextInput("anna@baander.app")
            compose.onNodeWithText("Password").performTextInput("secret123")
            press("Sign in")
            awaitButton("Settings")
            compose.onNodeWithContentDescription("Settings").performClick()
            compose.await("Sign out")

            key(KeyEvent.KEYCODE_ESCAPE)
            awaitButton("Settings")
            key(KeyEvent.KEYCODE_ESCAPE)
            compose.waitForIdle()
            assertEquals(Lifecycle.State.RESUMED, activity.state)
        }
    }
}
