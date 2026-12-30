package app.baander.design

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Row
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
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.unit.dp
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds

/** How far one press of an arrow key moves, as in the other clients. */
private val KeyStep = 10.seconds

/** The place a finger or a key has reached, until it is let go. */
@Stable
private class Seeking(position: State<Duration>, private val length: Duration, private val onSeek: State<(Duration) -> Unit>) : Slide {
    private var target by mutableStateOf<Duration?>(null)

    val shown by derivedStateOf { (target ?: position.value).coerceIn(Duration.ZERO, length) }
    override val share get() = shareOf(shown)
    override val stops get() = 0

    override fun moveTo(share: Double) = moveTo(length * share)
    override fun step(direction: Int) = moveTo(shown + KeyStep * direction)

    private fun moveTo(place: Duration) {
        target = place.coerceIn(Duration.ZERO, length)
    }

    override fun letGo() {
        val reached = target ?: return
        target = null
        onSeek.value(reached)
    }

    override fun giveUp() {
        target = null
    }

    fun shareOf(place: Duration): Float = if (length > Duration.ZERO) (place / length).toFloat().coerceIn(0f, 1f) else 0f
}

/**
 * The position in a song or film between its two times, for a [Well]. A finger drags the handle, the arrow keys move it
 * by ten seconds, and a screen reader sets it. [onSeek] is called once, when the finger or the key is let go. What the
 * device has already loaded, up to [loaded], is lighter than the rest. [label] is its name for a screen reader.
 */
@Composable
fun SeekBar(
    position: Duration,
    length: Duration,
    onSeek: (Duration) -> Unit,
    modifier: Modifier = Modifier,
    loaded: Duration = Duration.ZERO,
    label: String = stringResource(R.string.design_position),
) {
    val currentPosition = rememberUpdatedState(position)
    val currentOnSeek = rememberUpdatedState(onSeek)
    val seeking = remember(length) { Seeking(currentPosition, length, currentOnSeek) }
    val quiet = BaanderTheme.colors.wellSecondaryText
    Row(modifier, Arrangement.spacedBy(10.dp), Alignment.CenterVertically) {
        // A screen reader reads both times as the state of the bar.
        val silent = Modifier.clearAndSetSemantics {}
        val times = stringResource(R.string.design_position_of, clock(seeking.shown), clock(length))
        Text(clock(seeking.shown), TextRole.MonoSm, silent, quiet)
        Track(seeking, label, times, Modifier.weight(1f), seeking.shareOf(loaded))
        Text(clock(length), TextRole.MonoSm, silent, quiet)
    }
}

/** "4:03", and "1:04:03" from an hour on. */
fun clock(time: Duration): String = time.toComponents { hours, minutes, seconds, _ ->
    val end = seconds.toString().padStart(2, '0')
    if (hours == 0L) "$minutes:$end" else "$hours:${minutes.toString().padStart(2, '0')}:$end"
}
