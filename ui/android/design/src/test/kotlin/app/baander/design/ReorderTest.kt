package app.baander.design

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.input.InputModeManager
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.junit4.createComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performCustomAccessibilityActionWithLabel
import androidx.compose.ui.test.performKeyInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.pressKey
import androidx.compose.ui.test.requestFocus
import androidx.compose.ui.unit.dp
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

/** Rows of 56 dp in a list of 280 dp, under a head of the same height. */
@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
class ReorderTest {
    @get:Rule
    val compose = createComposeRule()

    private lateinit var input: InputModeManager
    private lateinit var reordering: Reordering
    private var rows by mutableStateOf(('A'..'E').map { "$it" })
    private val dropped = mutableListOf<List<String>>()

    private fun show() = compose.setContent {
        input = LocalInputModeManager.current
        BaanderTheme(Mood.Dark, form = Form.Phone) {
            val list = rememberLazyListState()
            val shift = { from: Int, to: Int -> rows = rows.toMutableList().apply { add(to, removeAt(from)) } }
            reordering = rememberReordering(list, first = 1, rows.size, shift, onDrop = { dropped += rows })
            LazyColumn(Modifier.fillMaxWidth().height(280.dp), list) {
                item { Box(Modifier.height(56.dp)) }
                itemsIndexed(rows, { _, row -> row }) { index, row ->
                    Box(reorderable(reordering, index).height(56.dp)) { DragHandle(reordering, index, "Move $row") }
                }
            }
        }
    }

    private fun handle(row: String) = compose.onNodeWithContentDescription("Move $row")

    private fun drag(row: String, rowsFurther: Float, thenLetGo: Boolean = true) {
        handle(row).performTouchInput {
            down(center)
            repeat(10) { moveBy(Offset(0f, (56.dp * rowsFurther / 10).toPx() + if (it == 0) viewConfiguration.touchSlop * (if (rowsFurther > 0) 1 else -1) else 0f)) }
            if (thenLetGo) up()
        }
        compose.waitForIdle()
    }

    @Test
    fun aRowThatIsDraggedOverOthersTradesPlacesAndTellsItsNewOrderOnce() {
        show()
        drag("A", 2f)
        assertEquals(listOf("B", "C", "A", "D", "E"), rows)
        assertEquals(listOf(rows), dropped)
        drag("C", -1f)
        assertEquals(listOf("C", "B", "A", "D", "E"), rows)
    }

    @Test
    fun aRowThatIsPutBackChangesNothing() {
        show()
        drag("B", 0.3f)
        assertEquals(emptyList<List<String>>(), dropped)
    }

    @Test
    fun aRowThatThePageLetsGoStaysWhateverTheFingerDoes() {
        show()
        drag("B", 1f, thenLetGo = false)
        compose.runOnIdle { reordering.end() }
        assertEquals(listOf(listOf("A", "C", "B", "D", "E")), dropped)
        compose.onRoot().performTouchInput {
            moveBy(Offset(0f, 112.dp.toPx()))
            up()
        }
        compose.waitForIdle()
        assertEquals(listOf("A", "C", "B", "D", "E"), rows)
        assertEquals(1, dropped.size)
        drag("B", -1f)
        assertEquals(listOf("A", "B", "C", "D", "E"), rows)
    }

    @Test
    fun theListScrollsWhileARowIsHeldAtItsEdge() {
        rows = ('A'..'Z').map { "$it" }
        show()
        handle("A").performTouchInput {
            down(center)
            moveBy(Offset(0f, viewConfiguration.touchSlop + 1))
            moveBy(Offset(0f, 190.dp.toPx()))
        }
        compose.waitForIdle()
        handle("A").performTouchInput { up() }
        compose.waitForIdle()
        assertEquals(('B'..'Z').map { "$it" } + "A", rows)
        assertEquals(1, dropped.size)
    }

    @Test
    fun theArrowKeysAndAScreenReaderMoveARowByOnePlace() {
        show()
        compose.runOnIdle { input.requestInputMode(InputMode.Keyboard) }
        handle("B").requestFocus()
        handle("B").performKeyInput { pressKey(Key.DirectionDown) }
        assertEquals(listOf("A", "C", "B", "D", "E"), rows)
        handle("B").performKeyInput { pressKey(Key.DirectionUp) }
        assertEquals(listOf("A", "B", "C", "D", "E"), rows)
        handle("B").performCustomAccessibilityActionWithLabel("Move up")
        assertEquals(listOf("B", "A", "C", "D", "E"), rows)
        handle("B").performCustomAccessibilityActionWithLabel("Move up")
        assertEquals("the first row stays", listOf("B", "A", "C", "D", "E"), rows)
        assertEquals(3, dropped.size)
    }
}
