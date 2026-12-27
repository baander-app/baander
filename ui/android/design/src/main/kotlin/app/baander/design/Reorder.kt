package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.focusable
import androidx.compose.foundation.gestures.detectVerticalDragGestures
import androidx.compose.foundation.gestures.scrollBy
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.PressInteraction
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyItemScope
import androidx.compose.foundation.lazy.LazyListItemInfo
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.CustomAccessibilityAction
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.customActions
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.compose.ui.zIndex

/**
 * Puts the rows of a list in another order. A row that a person drags by its [DragHandle] trades places with those that
 * it passes, and the list scrolls at its edges.
 */
@Stable
class Reordering internal constructor(
    private val list: LazyListState,
    private val onShift: (from: Int, to: Int) -> Unit,
    private val onDrop: () -> Unit,
) {
    internal var dragged by mutableIntStateOf(NONE)
        private set
    private var from = NONE

    /** Whether the dragged row has been in another place, also when it is back where it was. */
    private var hasShifted = false

    /** The upper edge of the dragged row as the finger holds it. Its place in the list follows. */
    private var top by mutableFloatStateOf(0f)
    private var first = 0
    private var count = 0

    /** The rows are [count] items of the list from its item [first] on. */
    internal fun arrange(first: Int, count: Int) {
        this.first = first
        this.count = count
    }

    internal fun start(row: Int) {
        top = placeOf(row)?.offset?.toFloat() ?: return
        dragged = row
        from = row
    }

    internal fun drag(by: Float) {
        top += by
        follow()
    }

    private fun follow() {
        val middle = top + (placeOf(dragged) ?: return).size / 2
        val over = list.layoutInfo.visibleItemsInfo.firstOrNull { middle >= it.offset && middle < it.offset + it.size } ?: return
        val to = (over.index - first).coerceIn(0, count - 1)
        if (to == dragged) return
        shift(dragged, to)
        dragged = to
    }

    private fun shift(from: Int, to: Int) {
        hasShifted = true
        // The list would otherwise stay with its first row and scroll along when that one moves.
        if (list.firstVisibleItemIndex - first in minOf(from, to)..maxOf(from, to)) {
            list.requestScrollToItem(list.firstVisibleItemIndex, list.firstVisibleItemScrollOffset)
        }
        onShift(from, to)
    }

    /** Lets go of the dragged row where it is. A page does that too when the rows have become others under the finger. */
    fun end() {
        val isDrop = hasShifted
        hasShifted = false
        dragged = NONE
        from = NONE
        if (isDrop) onDrop()
    }

    internal fun cancel() {
        if (dragged != from) onShift(dragged, from)
        end()
    }

    internal fun move(row: Int, by: Int): Boolean {
        if (row + by !in 0..<count) return false
        onShift(row, row + by)
        onDrop()
        return true
    }

    internal fun shiftOf(row: Int): Float = if (row == dragged) top - (placeOf(row)?.offset ?: return 0f) else 0f

    /** How far the dragged row reaches into the last [edge] of the list, negative at the upper end. */
    internal fun overlap(edge: Float): Float {
        val size = placeOf(dragged)?.size ?: return 0f
        val above = top - list.layoutInfo.viewportStartOffset - edge
        val below = top + size - list.layoutInfo.viewportEndOffset + edge
        return if (above < 0) above else below.coerceAtLeast(0f)
    }

    /** Scrolls a little, the faster the further the row overlaps. False at the end of the list. */
    internal suspend fun scroll(edge: Float): Boolean {
        val hasMoved = list.scrollBy(overlap(edge) / 8) != 0f
        if (hasMoved) follow()
        return hasMoved
    }

    private fun placeOf(row: Int): LazyListItemInfo? =
        if (row == NONE) null else list.layoutInfo.visibleItemsInfo.firstOrNull { it.index == first + row }

    private companion object {
        const val NONE = -1
    }
}

/**
 * For the [count] rows that begin at the item [first] of the [list]. [onShift] puts a row in another place at once, and
 * [onDrop] is called when a person has let go of a row that was moved, also when it is back in its first place.
 */
@Composable
fun rememberReordering(list: LazyListState, first: Int, count: Int, onShift: (from: Int, to: Int) -> Unit, onDrop: () -> Unit): Reordering {
    val shift by rememberUpdatedState(onShift)
    val drop by rememberUpdatedState(onDrop)
    val reordering = remember(list) { Reordering(list, { from, to -> shift(from, to) }, { drop() }) }
    reordering.arrange(first, count)
    val edge = with(LocalDensity.current) { 32.dp.toPx() }
    val isAtEdge by remember(reordering, edge) { derivedStateOf { reordering.overlap(edge) != 0f } }
    if (isAtEdge) LaunchedEffect(reordering) { while (reordering.scroll(edge)) withFrameNanos {} }
    return reordering
}

/** The row number [row] of a list whose rows can move. The others make room for the one that is dragged. */
@Composable
fun LazyItemScope.reorderable(reordering: Reordering, row: Int): Modifier =
    if (reordering.dragged == row) {
        Modifier.zIndex(1f).graphicsLayer { translationY = reordering.shiftOf(row) }.background(BaanderTheme.colors.background)
    } else {
        Modifier.animateItem(fadeInSpec = null, placementSpec = easeOut(80), fadeOutSpec = null)
    }

/**
 * What a person drags to move the row number [row], called [label] for a screen reader. The arrow keys move the row by
 * one place, and so do two actions of the screen reader.
 */
@Composable
fun DragHandle(reordering: Reordering, row: Int, label: String, modifier: Modifier = Modifier) {
    val interactions = rememberInteractions()
    val current by rememberUpdatedState(row)
    val up = CustomAccessibilityAction(stringResource(R.string.design_move_up)) { reordering.move(current, -1) }
    val down = CustomAccessibilityAction(stringResource(R.string.design_move_down)) { reordering.move(current, 1) }
    Box(
        modifier
            .size(TouchSize)
            // Otherwise the row would take its name.
            .semantics(mergeDescendants = true) {
                contentDescription = label
                customActions = listOf(up, down)
            }
            .onKeyEvent { event ->
                val by = when (event.key) {
                    Key.DirectionUp -> -1
                    Key.DirectionDown -> 1
                    else -> return@onKeyEvent false
                }
                event.type == KeyEventType.KeyDown && reordering.move(current, by)
            }
            .focusable(interactionSource = interactions)
            .dragged(interactions, reordering) { current }
            .states(interactions, Look.of(BaanderTheme.colors)),
        contentAlignment = Alignment.Center,
    ) {
        Icon(Lucide.GripVertical, color = BaanderTheme.colors.mutedForeground)
    }
}

private fun Modifier.dragged(interactions: MutableInteractionSource, reordering: Reordering, row: () -> Int): Modifier =
    pointerInput(reordering) {
        var pressed: PressInteraction.Press? = null
        fun release() {
            pressed?.let { interactions.tryEmit(PressInteraction.Release(it)) }
        }
        detectVerticalDragGestures(
            onDragStart = {
                pressed = PressInteraction.Press(Offset.Zero).also(interactions::tryEmit)
                reordering.start(row())
            },
            onDragEnd = {
                release()
                reordering.end()
            },
            onDragCancel = {
                release()
                reordering.cancel()
            },
        ) { change, by ->
            change.consume()
            reordering.drag(by)
        }
    }
