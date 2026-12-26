package app.baander

import android.content.Context
import android.content.pm.PackageManager
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class StartTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    @Test
    fun theAppStartsFromTheLauncherOfAPhoneAndOfATv() {
        val context = ApplicationProvider.getApplicationContext<Context>()
        val packages = context.packageManager
        val start = if (packages.hasSystemFeature(PackageManager.FEATURE_LEANBACK)) {
            packages.getLeanbackLaunchIntentForPackage(context.packageName)
        } else {
            packages.getLaunchIntentForPackage(context.packageName)
        }

        ActivityScenario.launch<MainActivity>(checkNotNull(start) { "The launcher of this device does not show the app." }).use {
            compose.onNodeWithText("Bånder").assertIsDisplayed()
        }
    }
}
