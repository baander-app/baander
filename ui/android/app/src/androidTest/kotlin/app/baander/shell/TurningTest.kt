package app.baander.shell

import android.app.Activity
import android.app.UiAutomation
import android.content.pm.PackageManager
import android.content.res.Configuration
import android.hardware.display.DisplayManager
import android.view.Display
import android.view.Surface
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.BaanderApplication
import app.baander.MainActivity
import app.baander.await
import app.baander.forgetServer
import app.baander.isShown
import org.junit.After
import org.junit.Assert.assertSame
import org.junit.Assume.assumeFalse
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** Turning the device changes the size of the window as folding, a split screen and a window that is dragged do. */
@RunWith(AndroidJUnit4::class)
class TurningTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    private val app = ApplicationProvider.getApplicationContext<BaanderApplication>()
    private val device = InstrumentationRegistry.getInstrumentation().uiAutomation

    @Before
    fun aDeviceThatTurns() {
        assumeFalse("Nobody turns a TV.", app.packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK))
        app.forgetServer()
    }

    @After
    fun turnBack() {
        device.setRotation(UiAutomation.ROTATION_UNFREEZE)
    }

    @Test
    fun thePageGoesOnInTheSameActivity() {
        ActivityScenario.launch(MainActivity::class.java).use { scenario ->
            lateinit var before: Activity
            scenario.onActivity { before = it }
            // Once the app is open: Android gives an app that opens the rotation from before its home screen.
            standAsMade(before)
            val lay = before.isLying
            compose.waitUntil(20_000) { compose.isShown("Your servers") || compose.isShown("Find your server") }
            if (compose.isShown("Find your server")) compose.onNode(hasText("Type an address instead") and hasClickAction()).performClick()
            compose.await("Connect")
            compose.onNode(hasSetTextAction()).performTextInput("music.baander.app")

            device.setRotation(UiAutomation.ROTATION_FREEZE_90)
            compose.waitUntil("the window has turned", 20_000) { before.isLying != lay }
            scenario.onActivity { assertSame(before, it) }
            compose.onNode(hasSetTextAction()).assertTextContains("music.baander.app", substring = true)

            // Before the app closes, for the same reason: the next one would open turned.
            standAsMade(before)
        }
    }

    private fun standAsMade(activity: Activity) {
        device.setRotation(UiAutomation.ROTATION_FREEZE_0)
        compose.waitUntil("the device stands as it was made", 20_000) { activity.isUnturned }
    }

    private val Activity.isLying get() = resources.configuration.orientation == Configuration.ORIENTATION_LANDSCAPE
    private val Activity.isUnturned get() = getSystemService(DisplayManager::class.java).getDisplay(Display.DEFAULT_DISPLAY).rotation == Surface.ROTATION_0
}
