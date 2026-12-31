package app.baander.design

import androidx.compose.foundation.layout.width
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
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
class ShareSliderTest {
    @get:Rule
    val compose = createComposeRule()

    private var place by mutableFloatStateOf(0.25f)
    private var isMirrored by mutableStateOf(false)
    private var held by mutableStateOf<Float?>(null)
    private val chosen = mutableListOf<Float>()
    private val steps = mutableListOf<Int>()
    private val slider get() = compose.onNodeWithContentDescription("Place")

    @Before
    fun showAQuarter() {
        compose.setContent {
            BaanderTheme {
                val choice = rememberShareChoice(place, chosen::add, steps::add)
                held = choice.held
                ShareSlider(choice, "Place", "The Bridge", "The Road North", Modifier.width(300.dp), isMirrored)
            }
        }
    }

    private fun shown() = slider.fetchSemanticsNode().config[SemanticsProperties.ProgressBarRangeInfo].current

    @Test
    fun aDragTellsThePlaceUnderTheFingerAndOpensItWhenItIsLetGo() {
        slider.performTouchInput {
            down(center)
            moveTo(center.copy(x = width * 0.8f))
        }
        compose.waitForIdle()
        assertEquals(0.8f, held!!, 0.01f)
        assertEquals(emptyList<Float>(), chosen)
        slider.performTouchInput { up() }
        compose.waitForIdle()
        assertEquals(null, held)
        assertEquals(0.8f, chosen.single(), 0.01f)
    }

    @Test
    fun theHandleWaitsWhereItWasLetGoUntilSomethingElseIsShown() {
        slider.performTouchInput { click(center) }
        assertEquals("The place is not there yet.", 0.5f, shown(), 0.01f)
        place = 0.49f
        compose.waitForIdle()
        assertEquals(0.49f, shown(), 0.001f)
    }

    @Test
    fun anArrowKeyGoesTheWayThatItPoints() {
        slider.requestFocus()
        slider.performKeyInput { pressKey(Key.DirectionRight) }
        slider.performKeyInput { pressKey(Key.DirectionLeft) }
        isMirrored = true
        slider.performKeyInput { pressKey(Key.DirectionLeft) }
        assertEquals(listOf(1, -1, 1), steps)
        assertEquals("A key that is let go opens nothing.", emptyList<Float>(), chosen)
    }

    @Test
    fun aMirroredOneBeginsAtTheRight() {
        isMirrored = true
        slider.performTouchInput { click(centerRight) }
        slider.performTouchInput { click(centerLeft) }
        for ((reached, end) in chosen.zip(listOf(0f, 1f))) assertEquals(end, reached, 0.01f)
        assertEquals(2, chosen.size)
    }

    @Test
    fun aScreenReaderHearsThePlaceAndSetsIt() {
        slider.assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "The Bridge"))
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.ProgressBarRangeInfo, ProgressBarRangeInfo(0.25f, 0f..1f)))
            .performSemanticsAction(SemanticsActions.SetProgress) { assertTrue(it(0.5f)) }
        assertEquals(listOf(0.5f), chosen)
    }
}
