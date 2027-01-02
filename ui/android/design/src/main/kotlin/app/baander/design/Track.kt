package app.baander.design

import androidx.compose.foundation.focusable
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.awaitHorizontalTouchSlopOrCancellation
import androidx.compose.foundation.gestures.horizontalDrag
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.scale
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.input.pointer.AwaitPointerEventScope
import androidx.compose.ui.input.pointer.PointerInputChange
import androidx.compose.ui.input.pointer.changedToUp
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.semantics.ProgressBarRangeInfo
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.progressBarRangeInfo
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.setProgress
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/** What is filled is told from the rest by its thickness, because no two colors of a mood differ enough. */
private val FilledHeight = 4.dp
private val EmptyHeight = 2.dp
private val HandleSize = 14.dp

/** What the handle of a [Track] stands for. A place is a share of the whole track, from 0 to 1. */
interface Slide {
    /** The place that the handle has reached, or otherwise the present one. */
    val share: Float

    /** The places between the two ends, for a screen reader that goes from one to the next. 0 when there is any number. */
    val stops: Int

    fun moveTo(share: Double)

    /** One press of an arrow key, towards the end of the track with 1 and towards its beginning with -1. */
    fun step(direction: Int)

    /** Does what the handle was moved for, unless nothing has moved it: the key that moved the focus here is let go here too. */
    fun letGo()
    fun giveUp()
}

/**
 * A line with a handle that a finger, the arrow keys and a screen reader move. The part up to [loaded] is lighter than the rest.
 * A [mirrored] one begins at the right. A screen reader moves by shares, which count from the beginning in both.
 */
@Composable
internal fun Track(slide: Slide, label: String, state: String, modifier: Modifier = Modifier, loaded: Float = 0f, mirrored: Boolean = false) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val reach = LocalReach.current
    Box(
        modifier
            .reaching(reach)
            .height(TouchSize)
            .pointerInput(slide, mirrored) { awaitEachGesture { follow(slide, mirrored) } }
            .semantics(mergeDescendants = true) {
                contentDescription = label
                stateDescription = state
                progressBarRangeInfo = ProgressBarRangeInfo(slide.share, 0f..1f, slide.stops)
                setProgress { share ->
                    slide.moveTo(share.toDouble())
                    slide.letGo()
                    true
                }
            }
            .onFocusChanged { if (!it.isFocused) slide.giveUp() }
            .onKeyEvent { event ->
                val direction = when (event.key) {
                    Key.DirectionLeft -> if (mirrored) 1 else -1
                    Key.DirectionRight -> if (mirrored) -1 else 1
                    else -> return@onKeyEvent false
                }
                if (event.type == KeyEventType.KeyDown) slide.step(direction) else slide.letGo()
                true
            }
            .focusable(interactionSource = interactions)
            .within(reach),
        contentAlignment = Alignment.Center,
    ) {
        Box(
            Modifier
                .fillMaxWidth()
                .height(28.dp)
                .states(interactions, Look.of(colors), Radius.Sm)
                .scale(if (mirrored) -1f else 1f, 1f)
                .drawBehind {
                    val end = size.width * slide.share
                    fun part(width: Float, height: Dp, color: Color, alpha: Float = 1f) {
                        val high = height.toPx()
                        drawRoundRect(color, Offset(0f, (size.height - high) / 2), Size(width, high), CornerRadius(high / 2), alpha = alpha)
                    }
                    part(size.width, EmptyHeight, colors.inputBoundary)
                    part(size.width, EmptyHeight, colors.foreground, alpha = 0.1f)
                    part(size.width * loaded, EmptyHeight, colors.foreground, alpha = 0.3f)
                    part(end, FilledHeight, colors.primary)
                    val line = 2.dp.toPx()
                    val radius = (HandleSize.toPx() - line) / 2
                    drawCircle(colors.foreground, radius, Offset(end, center.y))
                    drawCircle(colors.primary, radius, Offset(end, center.y), style = Stroke(line))
                },
        )
    }
}

/** A tap moves to its place, and so does a finger that drags sideways. One that scrolls the page changes nothing. */
private suspend fun AwaitPointerEventScope.follow(slide: Slide, mirrored: Boolean) {
    fun moveTo(change: PointerInputChange) {
        val share = change.position.x.toDouble() / size.width
        slide.moveTo(if (mirrored) 1 - share else share)
    }

    val down = awaitFirstDown()
    moveTo(down)
    val drag = awaitHorizontalTouchSlopOrCancellation(down.id) { change, _ ->
        change.consume()
        moveTo(change)
    }
    val isDone = if (drag == null) {
        currentEvent.changes.any { it.id == down.id && it.changedToUp() }
    } else {
        horizontalDrag(drag.id) { change ->
            change.consume()
            moveTo(change)
        }
    }
    if (isDone) slide.letGo() else slide.giveUp()
}
