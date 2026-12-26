package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.test.ComposeUiTestConfig
import androidx.compose.ui.test.junit4.v2.createComposeRule
import com.github.takahirom.roborazzi.ExperimentalRoborazziApi
import com.github.takahirom.roborazzi.captureScreenRoboImage
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

/** Compares what lies over a page with its picture, on a screen of each form. Without touch, the first control has the focus. */
@OptIn(ExperimentalRoborazziApi::class)
@RunWith(ParameterizedRobolectricTestRunner::class)
class OverlayScreenshotTest(private val screen: Screen, private val mood: Mood, private val textSize: Int) {
    enum class Screen(val qualifiers: String, val form: Form, val inputMode: InputMode) {
        Phone("w412dp-h700dp-hdpi", Form.Phone, InputMode.Touch),
        Tablet("w800dp-h600dp-mdpi", Form.Tablet, InputMode.Keyboard),
        Tv("w960dp-h540dp-mdpi", Form.Tv, InputMode.Keyboard),
    }

    @get:Rule
    val compose = createComposeRule(ComposeUiTestConfig(inputMode = screen.inputMode))

    private fun show(name: String, content: @Composable () -> Unit) {
        RuntimeEnvironment.setQualifiers(screen.qualifiers)
        RuntimeEnvironment.setFontScale(textSize / 100f)
        compose.setContent {
            BaanderTheme(mood, form = screen.form) {
                Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background)) {
                    Cover()
                    content()
                }
            }
        }
        compose.focusTopWindow()
        compose.waitForIdle()
        captureScreenRoboImage("src/test/screenshots/$name-$screen-$mood-$textSize.png")
    }

    @Test
    fun aQuestionLooksAsRecorded() = show("Question") {
        Question(
            "Play the original over mobile data?",
            "Your server cannot make this film smaller. The original uses about 9 GB.",
            accept = "Play",
            onAccept = {},
            decline = "Not now",
            onDecline = {},
        )
    }

    @Test
    fun aSheetLooksAsRecorded() = show("Sheet") {
        Sheet("Play on", {}) {
            RadioRow("This device", true, {}, subtitle = "Playing here")
            RadioRow("Living room TV", false, {}, subtitle = "Android TV")
        }
    }

    companion object {
        @JvmStatic
        @Parameters(name = "{0}, {1}, {2} percent")
        fun cases() = Screen.entries.flatMap { screen ->
            val moods = if (screen == Screen.Phone) listOf(Mood.Dark, Mood.Balanced) else listOf(Mood.Dark)
            moods.flatMap { mood -> listOf(100, 200).map { arrayOf<Any>(screen, mood, it) } }
        }
    }
}
