package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.testTag
import androidx.compose.ui.test.junit4.v2.createComposeRule
import androidx.compose.ui.test.onNodeWithTag
import com.github.takahirom.roborazzi.captureRoboImage
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

/** Compares every group of controls with its picture in `src/test/screenshots`. */
@RunWith(ParameterizedRobolectricTestRunner::class)
class ScreenshotTest(private val sample: Sample, private val mood: Mood, private val textSize: Int) {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun theControlsLookAsRecorded() {
        RuntimeEnvironment.setFontScale(textSize / 100f)
        compose.setContent {
            BaanderTheme(mood, form = sample.form) {
                Box(Modifier.testTag("sample").background(BaanderTheme.colors.background)) { sample.content() }
            }
        }
        compose.focusTopWindow()
        compose.onNodeWithTag("sample").captureRoboImage("src/test/screenshots/$sample-$mood-$textSize.png")
    }

    companion object {
        @JvmStatic
        @Parameters(name = "{0}, {1}, {2} percent")
        fun cases() = Sample.entries.flatMap { sample ->
            val moods = if (sample.form == Form.Tv) listOf(Mood.Dark) else listOf(Mood.Dark, Mood.Balanced)
            moods.flatMap { mood -> listOf(100, 200).map { arrayOf<Any>(sample, mood, it) } }
        }
    }
}
