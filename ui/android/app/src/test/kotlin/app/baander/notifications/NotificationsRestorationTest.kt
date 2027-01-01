package app.baander.notifications

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollToIndex
import androidx.lifecycle.SavedStateHandle
import app.baander.TestApp
import app.baander.await
import app.baander.listening.SampleListening
import app.baander.press
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Android has ended the app and kept where somebody was in the notifications. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class NotificationsRestorationTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private fun appWithManyNotifications() = TestApp().also { app ->
        SampleListening(app.core).into(app)
        SampleNotifications(app.core).apply {
            serve()
            addOld(120)
        }
    }

    @Test
    fun theNotificationsComeBackWhereTheyWereScrolledToAlsoBeyondTheFirstPart() {
        val android = StateRestorationTester(compose)
        var app = appWithManyNotifications()
        android.setContent { app.Content() }
        compose.await("Recently played")
        compose.press("Settings")
        compose.press("Notifications")
        compose.await("Party invitation")
        // The head stands above the notifications.
        for (index in listOf(45, 90)) {
            compose.onNode(hasScrollToIndexAction()).performScrollToIndex(1 + index)
            compose.await("Old notification ${index - 4}")
        }

        val saved = app.keptByAndroid()
        app = appWithManyNotifications().also { it.saved = SavedStateHandle.createHandle(saved, null) }
        app.core.beSlow()
        android.emulateSavedInstanceStateRestore()
        for (name in app.core.slow) {
            app.core.arrive(name)
            compose.waitForIdle()
        }
        compose.await("Old notification 86")
        compose.onNodeWithText("Old notification 86").assertIsDisplayed()
    }
}
