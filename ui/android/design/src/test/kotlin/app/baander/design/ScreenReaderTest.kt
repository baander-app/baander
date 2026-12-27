package app.baander.design

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.input.InputModeManager
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.isRoot
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performKeyInput
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.pressKey
import androidx.compose.ui.test.requestFocus
import androidx.compose.ui.unit.dp
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** What a screen reader hears and does that no finger does, and where the focus of a keyboard goes. */
@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-mdpi")
class ScreenReaderTest {
    @get:Rule
    val compose = createComposeRule()

    @Test
    fun theMenuOpensAtTheItemWithoutAFinger() {
        compose.setContent {
            BaanderTheme(Mood.Dark, form = Form.Phone) {
                Column(Modifier.padding(top = 400.dp)) { ListRow("Late Bloom", {}, menu = { listOf(MenuItem("Play next") {}) }) }
            }
        }
        val row = compose.onNodeWithText("Late Bloom")
        val action = row.fetchSemanticsNode().config[SemanticsActions.OnLongClick]
        assertEquals("Open menu", action.label)
        row.performSemanticsAction(SemanticsActions.OnLongClick)
        val menu = compose.onAllNodes(isRoot()).onLast().fetchSemanticsNode()
        val place = compose.onNodeWithText("Play next").fetchSemanticsNode().positionOnScreen
        assertTrue("the menu at $place", place.y > 400 && place.x > 100)
        assertEquals("a window of its own", true, menu.root != row.fetchSemanticsNode().root)
    }

    @Test
    fun aHandleIsNotTheNameOfItsRow() {
        compose.setContent {
            BaanderTheme(Mood.Dark, form = Form.Phone) {
                val moves = rememberReordering(rememberLazyListState(), first = 0, count = 2, onShift = { _, _ -> }, onDrop = {})
                ListRow("Late Bloom", {}, end = { DragHandle(moves, 0, "Move Late Bloom") })
            }
        }
        compose.onNodeWithText("Late Bloom").assert(SemanticsMatcher.keyNotDefined(SemanticsProperties.ContentDescription))
        compose.onNodeWithContentDescription("Move Late Bloom").assert(SemanticsMatcher.keyIsDefined(SemanticsActions.CustomActions))
    }

    @Test
    fun aRowAndAStationSayThatTheyAreSelectedAndPlay() {
        compose.setContent {
            BaanderTheme(Mood.Dark, form = Form.Tv) {
                Column {
                    ListRow("Late Bloom", {}, isSelected = true)
                    StationTile("Radio Kysten", {}, isPlaying = true)
                }
            }
        }
        compose.onNodeWithText("Late Bloom").assertIsSelected()
        compose.onNodeWithText("Radio Kysten").assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Playing"))
    }

    @Test
    fun whatLiesOverAPageTakesTheFocusAndGivesItBack() {
        var isOpen by mutableStateOf(false)
        lateinit var input: InputModeManager
        compose.setContent {
            input = LocalInputModeManager.current
            BaanderTheme(Mood.Dark, form = Form.Phone) {
                FocusReturns(isOpen) {
                    Column(Modifier.below(isOpen)) {
                        Button("First", {})
                        Button("Open", { isOpen = true })
                    }
                    if (isOpen) {
                        Column(Modifier.over().fillMaxSize()) {
                            Button("Inside", {})
                            Button("Close", { isOpen = false })
                        }
                    }
                }
            }
        }
        compose.runOnIdle { input.requestInputMode(InputMode.Keyboard) }
        compose.onNodeWithText("Open").requestFocus().performKeyInput { pressKey(Key.Enter) }
        compose.onNodeWithText("Inside").assertIsFocused().performKeyInput { pressKey(Key.Tab) }
        compose.onNodeWithText("Close").assertIsFocused().performKeyInput { pressKey(Key.Tab) }
        compose.onNodeWithText("Inside").assertIsFocused()
        compose.onNodeWithText("Close").requestFocus().performKeyInput { pressKey(Key.Enter) }
        compose.onNodeWithText("Open").assertIsFocused()
        compose.onNodeWithText("Open").performClick()
    }
}
