package app.baander.design

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.getValue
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
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertTouchHeightIsEqualTo
import androidx.compose.ui.test.center
import androidx.compose.ui.test.click
import androidx.compose.ui.test.junit4.v2.createComposeRule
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
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds

@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
class SeekBarTest {
    @get:Rule
    val compose = createComposeRule()

    private var position by mutableStateOf(100.seconds)
    private val seeks = mutableListOf<Duration>()
    private val bar get() = compose.onNodeWithContentDescription("Position")

    @Before
    fun showASongOf200SecondsInTheMiddle() {
        compose.setContent {
            BaanderTheme {
                Column(Modifier.height(200.dp).verticalScroll(rememberScrollState())) {
                    Row {
                        PlayButton(playing = true, {})
                        SeekBar(position, 200.seconds, {
                            seeks += it
                            position = it
                        }, Modifier.weight(1f))
                    }
                    Spacer(Modifier.height(400.dp))
                }
            }
        }
    }

    @Test
    fun aTapSeeksToItsPlace() {
        bar.performTouchInput { click(center.copy(x = width * 0.25f)) }
        assertEquals(listOf(50.seconds), seeks)
    }

    @Test
    fun aFingerDragsTheHandleAndSeeksWhenItLetsGo() {
        bar.performTouchInput {
            down(center)
            moveTo(center.copy(x = width * 0.7f))
            moveTo(center.copy(x = width * 0.9025f))
        }
        bar.assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "3:00 of 3:20"))
        assertEquals(emptyList<Duration>(), seeks)

        bar.performTouchInput { up() }
        assertEquals(listOf(180L), seeks.map { it.inWholeSeconds })
    }

    @Test
    fun aFingerThatScrollsThePageDoesNotSeek() {
        bar.performTouchInput {
            down(center)
            moveBy(center.copy(x = 0f, y = -300f))
            up()
        }
        assertEquals(emptyList<Duration>(), seeks)
    }

    @Test
    fun theArrowKeysMoveByTenSecondsAndStopAtTheEnds() {
        bar.requestFocus()
        for (key in listOf(Key.DirectionRight, Key.DirectionLeft, Key.DirectionLeft)) bar.performKeyInput { pressKey(key) }
        assertEquals(listOf(110.seconds, 100.seconds, 90.seconds), seeks)

        position = 5.seconds
        bar.performKeyInput { pressKey(Key.DirectionLeft) }
        assertEquals(Duration.ZERO, seeks.last())
    }

    @Test
    fun aHeldKeyGoesOnAndSeeksOnceWhenItIsLetGo() {
        bar.requestFocus()
        bar.performKeyInput {
            keyDown(Key.DirectionRight)
            advanceEventTime(1_000)
        }
        assertEquals(emptyList<Duration>(), seeks)

        bar.performKeyInput { keyUp(Key.DirectionRight) }
        assertEquals(1, seeks.size)
        assertTrue("The held key moved only to ${seeks.single()}.", seeks.single() > 120.seconds)
    }

    @Test
    fun theKeyThatBroughtTheFocusDoesNotSeek() {
        val button = compose.onNodeWithContentDescription("Pause")
        button.requestFocus()
        button.performKeyInput { pressKey(Key.DirectionRight) }
        bar.assertIsFocused()
        assertEquals(emptyList<Duration>(), seeks)
    }

    @Test
    fun aScreenReaderReadsAndSetsThePosition() {
        bar.assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "1:40 of 3:20"))
            .assert(SemanticsMatcher.expectValue(SemanticsProperties.ProgressBarRangeInfo, ProgressBarRangeInfo(0.5f, 0f..1f)))
            .performSemanticsAction(SemanticsActions.SetProgress) { it.invoke(0.75f) }
        assertEquals(listOf(150.seconds), seeks)
    }

    @Test
    fun aFingerHasRoomForIt() {
        bar.assertIsDisplayed().assertTouchHeightIsEqualTo(48.dp)
    }
}
