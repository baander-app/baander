package app.baander.design

import androidx.compose.foundation.focusable
import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.awaitHorizontalTouchSlopOrCancellation
import androidx.compose.foundation.gestures.horizontalDrag
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Stable
import androidx.compose.runtime.State
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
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
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.ProgressBarRangeInfo
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.progressBarRangeInfo
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.setProgress
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.unit.dp
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds

/** How far one press of an arrow key moves, as in the other clients. */
private val KeyStep = 10.seconds

private val TrackHeight = 4.dp
private val HandleSize = 14.dp

/** The place a finger or a key has reached, until it is let go. */
@Stable
private class Seeking(position: State<Duration>, private val length: Duration, private val onSeek: State<(Duration) -> Unit>) {
    private var target by mutableStateOf<Duration?>(null)

    val shown by derivedStateOf { (target ?: position.value).coerceIn(Duration.ZERO, length) }

    fun moveTo(place: Duration) {
        target = place.coerceIn(Duration.ZERO, length)
    }

    /** Seeks, unless nothing was held: the key that moved the focus here is let go here too. */
    fun letGo() {
        val reached = target ?: return
        target = null
        onSeek.value(reached)
    }

    fun giveUp() {
        target = null
    }

    fun at(share: Double): Duration = length * share.coerceIn(0.0, 1.0)

    fun share(): Float = shareOf(shown)

    fun shareOf(place: Duration): Float = if (length > Duration.ZERO) (place / length).toFloat().coerceIn(0f, 1f) else 0f
}

/**
 * The position in a song or film between its two times, for a [Well]. A finger drags the handle, the arrow keys move it
 * by ten seconds, and a screen reader sets it. [onSeek] is called once, when the finger or the key is let go. What the
 * device has already loaded, up to [loaded], is lighter than the rest.
 */
@Composable
fun SeekBar(position: Duration, length: Duration, onSeek: (Duration) -> Unit, modifier: Modifier = Modifier, loaded: Duration = Duration.ZERO) {
    val currentPosition = rememberUpdatedState(position)
    val currentOnSeek = rememberUpdatedState(onSeek)
    val seeking = remember(length) { Seeking(currentPosition, length, currentOnSeek) }
    val quiet = BaanderTheme.colors.wellSecondaryText
    Row(modifier, Arrangement.spacedBy(10.dp), Alignment.CenterVertically) {
        // A screen reader reads both times as the state of the bar.
        val silent = Modifier.clearAndSetSemantics {}
        Text(clock(seeking.shown), TextRole.MonoSm, silent, quiet)
        Track(seeking, stringResource(R.string.design_position_of, clock(seeking.shown), clock(length)), loaded, Modifier.weight(1f))
        Text(clock(length), TextRole.MonoSm, silent, quiet)
    }
}

@Composable
private fun Track(seeking: Seeking, state: String, loaded: Duration, modifier: Modifier) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val label = stringResource(R.string.design_position)
    Box(
        modifier
            .height(TouchSize)
            .pointerInput(seeking) { awaitEachGesture { follow(seeking) } }
            .semantics(mergeDescendants = true) {
                contentDescription = label
                stateDescription = state
                progressBarRangeInfo = ProgressBarRangeInfo(seeking.share(), 0f..1f)
                setProgress { share ->
                    seeking.moveTo(seeking.at(share.toDouble()))
                    seeking.letGo()
                    true
                }
            }
            .onFocusChanged { if (!it.isFocused) seeking.giveUp() }
            .onKeyEvent { event ->
                val step = when (event.key) {
                    Key.DirectionLeft -> -KeyStep
                    Key.DirectionRight -> KeyStep
                    else -> return@onKeyEvent false
                }
                if (event.type == KeyEventType.KeyDown) seeking.moveTo(seeking.shown + step) else seeking.letGo()
                true
            }
            .focusable(interactionSource = interactions),
        contentAlignment = Alignment.Center,
    ) {
        Box(
            Modifier
                .fillMaxWidth()
                .height(28.dp)
                .states(interactions, Look.of(colors), Radius.Sm)
                .drawBehind {
                    val track = TrackHeight.toPx()
                    val top = (size.height - track) / 2
                    val end = size.width * seeking.share()
                    val corner = CornerRadius(track / 2)
                    drawRoundRect(colors.inputBoundary, Offset(0f, top), Size(size.width, track), corner)
                    drawRoundRect(colors.foreground, Offset(0f, top), Size(size.width, track), corner, alpha = 0.1f)
                    drawRoundRect(colors.foreground, Offset(0f, top), Size(size.width * seeking.shareOf(loaded), track), corner, alpha = 0.3f)
                    drawRoundRect(colors.primary, Offset(0f, top), Size(end, track), corner)
                    val line = 2.dp.toPx()
                    val radius = (HandleSize.toPx() - line) / 2
                    drawCircle(colors.foreground, radius, Offset(end, center.y))
                    drawCircle(colors.primary, radius, Offset(end, center.y), style = Stroke(line))
                },
        )
    }
}

/** A tap moves to its place, and so does a finger that drags sideways. One that scrolls the page changes nothing. */
private suspend fun AwaitPointerEventScope.follow(seeking: Seeking) {
    fun moveTo(change: PointerInputChange) = seeking.moveTo(seeking.at(change.position.x.toDouble() / size.width))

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
    if (isDone) seeking.letGo() else seeking.giveUp()
}

/** "4:03", and "1:04:03" from an hour on. */
fun clock(time: Duration): String = time.toComponents { hours, minutes, seconds, _ ->
    val end = seconds.toString().padStart(2, '0')
    if (hours == 0L) "$minutes:$end" else "$hours:${minutes.toString().padStart(2, '0')}:$end"
}
