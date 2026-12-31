package app.baander.design

import androidx.compose.foundation.layout.width
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.semantics.ProgressBarRangeInfo
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.click
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performKeyInput
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.pressKey
import androidx.compose.ui.test.requestFocus
import androidx.compose.ui.unit.dp
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
class StepSliderTest {
    @get:Rule
    val compose = createComposeRule()

    private var page by mutableIntStateOf(3)
    private var isMirrored by mutableStateOf(false)
    private var held by mutableStateOf<Int?>(null)
    private val chosen = mutableListOf<Int>()
    private val slider get() = compose.onNodeWithContentDescription("Page")

    @Before
    fun showPage3Of11() {
        compose.setContent {
            BaanderTheme {
                val choice = rememberStepChoice(page, 11) {
                    chosen += it
                    page = it
                }
                held = choice.held
                StepSlider(choice, "Page", "Page ${choice.shown} of 11", Modifier.width(300.dp), isMirrored)
            }
        }
    }

    @Test
    fun aTapOpensThePageAtItsPlace() {
        slider.performTouchInput { click(center) }
        slider.performTouchInput { click(centerLeft) }
        slider.performTouchInput { click(centerRight) }
        assertEquals(listOf(6, 1, 11), chosen)
    }

    @Test
    fun aDragTellsThePageUnderTheFingerAndOpensItWhenItIsLetGo() {
        slider.performTouchInput {
            down(center)
            moveTo(center.copy(x = width * 0.8f))
        }
        compose.waitForIdle()
        assertEquals(9, held)
        assertEquals(emptyList<Int>(), chosen)
        slider.performTouchInput { up() }
        compose.waitForIdle()
        assertEquals(null, held)
        assertEquals(listOf(9), chosen)
    }

    @Test
    fun anArrowKeyMovesByOnePageAndStopsAtTheEnds() {
        slider.requestFocus()
        repeat(3) { slider.performKeyInput { pressKey(Key.DirectionLeft) } }
        slider.performKeyInput { pressKey(Key.DirectionRight) }
        assertEquals(listOf(2, 1, 1, 2), chosen)
    }

    @Test
    fun aMirroredOneBeginsAtTheRight() {
        isMirrored = true
        slider.performTouchInput { click(centerRight) }
        slider.performTouchInput { click(centerLeft) }
        slider.performTouchInput {
            down(center)
            moveTo(center.copy(x = width * 0.8f))
            up()
        }
        assertEquals(listOf(1, 11, 3), chosen)

        slider.requestFocus()
        slider.performKeyInput { pressKey(Key.DirectionLeft) }
        slider.performKeyInput { pressKey(Key.DirectionRight) }
        assertEquals(listOf(4, 3), chosen.drop(3))
        slider.assert(SemanticsMatcher.expectValue(SemanticsProperties.ProgressBarRangeInfo, ProgressBarRangeInfo(0.2f, 0f..1f, steps = 9)))
            .performSemanticsAction(SemanticsActions.SetProgress) { assertTrue(it(0.3f)) }
        assertEquals(4, chosen.last())
    }

    @Test
    fun aScreenReaderGoesFromPageToPage() {
        slider.assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Page 3 of 11"))
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.ProgressBarRangeInfo, ProgressBarRangeInfo(0.2f, 0f..1f, steps = 9)))
            .performSemanticsAction(SemanticsActions.SetProgress) { assertTrue(it(0.3f)) }
        assertEquals(listOf(4), chosen)
    }
}
