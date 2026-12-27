package app.baander

import android.content.pm.PackageManager
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.platform.LocalNetwork
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class StartTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    @Test
    fun theAppStartsFromTheLauncherOfAPhoneAndOfATv() {
        val context = ApplicationProvider.getApplicationContext<BaanderApplication>()
        val packages = context.packageManager
        val isTv = packages.hasSystemFeature(PackageManager.FEATURE_LEANBACK)
        val start = if (isTv) packages.getLeanbackLaunchIntentForPackage(context.packageName) else packages.getLaunchIntentForPackage(context.packageName)
        if (!isTv) context.forgetServer()
        val title = when {
            isTv -> "Bånder"
            LocalNetwork(context).isClosed -> "Find your server"
            else -> "Your servers"
        }

        ActivityScenario.launch<MainActivity>(checkNotNull(start) { "The launcher of this device does not show the app." }).use {
            compose.await(title)
            compose.onNodeWithText(title).assertIsDisplayed()
        }
    }
}
