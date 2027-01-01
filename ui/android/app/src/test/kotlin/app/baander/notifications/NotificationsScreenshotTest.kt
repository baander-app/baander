package app.baander.notifications

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import app.baander.FakeCore
import app.baander.TestApp
import app.baander.await
import app.baander.awaitPictures
import app.baander.checkAccessibility
import app.baander.hold
import app.baander.listening.SampleListening
import app.baander.notifications.SampleNotifications.Companion.KINDS_NOT_LOADED
import app.baander.notifications.SampleNotifications.Companion.NOT_LOADED
import app.baander.notifications.SampleNotifications.Companion.failed
import app.baander.press
import com.github.takahirom.roborazzi.ExperimentalRoborazziApi
import com.github.takahirom.roborazzi.captureScreenRoboImage
import java.util.TimeZone
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

/** Compares the notifications and the choice of their kinds with their pictures in `src/test/screenshots`, on phones and on a tablet. */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class NotificationsScreenshotTest(private val page: Sample, private val screen: Screen, private val isDark: Boolean, private val textSize: Int) {
    enum class Screen(val size: String) {
        Phone("w412dp-h892dp-port"),
        SmallPhone("w360dp-h640dp-port"),
        PhoneSideways("w892dp-h412dp-land"),
        Tablet("w1280dp-h800dp-land"),
    }

    /** What tells that a page is there, what is pressed after the list has come, and what the core says besides the sample. */
    enum class Sample(val shown: String, val way: ComposeTestRule.() -> Unit = {}, val prepare: FakeCore.(SampleNotifications) -> Unit = {}) {
        List("Party invitation"),
        ListRead("Party invitation", {}, { sample -> sample.change { all -> all.map { it.copy(isRead = true) } } }),
        ListEmpty("No notifications", {}, { sample -> sample.change { emptyList() } }),
        ListFailed(NOT_LOADED, {}, { serve("notifications.list") { failed(NOT_LOADED) } }),
        ListLoading("Choose notifications", {}, { serve("notifications.list") { """{"rows":[],"loading":true}""" } }),
        Menu("Delete", { await("Party invitation"); hold("Party invitation") }),
        Kinds("When Bånder has finished reading a library.", { press("Choose notifications") }),
        KindsFailed(KINDS_NOT_LOADED, { press("Choose notifications") }, { serve("notifications.kinds") { failed(KINDS_NOT_LOADED) } }),
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    @Test
    fun thePageLooksAsRecorded() {
        TimeZone.setDefault(TimeZone.getTimeZone("Europe/Copenhagen"))
        RuntimeEnvironment.setQualifiers("en-rUS-${screen.size}-${if (isDark) "night" else "notnight"}-${if ("Phone" in screen.name) "hdpi" else "mdpi"}")
        RuntimeEnvironment.setFontScale(textSize / 100f)
        val app = TestApp()
        SampleListening(app.core).into(app)
        val sample = SampleNotifications(app.core).also { it.serve() }
        page.prepare(app.core, sample)
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.press(if (screen == Screen.Tablet) "Account and settings" else "Settings")
        compose.press("Notifications")
        compose.await("Choose notifications")
        page.way(compose)
        compose.await(page.shown)
        compose.awaitPictures(app.grethe.covers)
        compose.runOnIdle { compose.activity.window.decorView.invalidate() }
        captureScreenRoboImage("src/test/screenshots/Notifications$page-$screen-${if (isDark) "Dark" else "Light"}-$textSize.png")
        compose.checkAccessibility(withKeys = isDark && textSize == 100)
    }

    companion object {
        private val inLargeText = listOf(Sample.List, Sample.ListFailed, Sample.Menu, Sample.Kinds)

        @JvmStatic
        @Parameters(name = "{0}, {1}, dark {2}, {3} percent")
        fun cases(): kotlin.collections.List<Array<Any>> =
            Sample.entries.flatMap { page -> listOf(true, false).map { arrayOf<Any>(page, Screen.Phone, it, 100) } } +
                listOf(Sample.List, Sample.ListEmpty, Sample.Kinds).flatMap { page -> listOf(true, false).map { arrayOf<Any>(page, Screen.Tablet, it, 100) } } +
                inLargeText.map { arrayOf<Any>(it, Screen.Phone, true, 200) } +
                listOf(Sample.List, Sample.Kinds).flatMap { page ->
                    listOf(
                        arrayOf<Any>(page, Screen.Tablet, true, 200), arrayOf<Any>(page, Screen.SmallPhone, false, 200), arrayOf<Any>(page, Screen.PhoneSideways, true, 100),
                    )
                }
    }
}
