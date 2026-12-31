package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Stable
import androidx.compose.runtime.State
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import kotlin.math.roundToInt

/**
 * A place in something that has no steps, such as a book, as a share of it. While a finger holds the handle, [held] is the
 * place under it. Until something is shown from the place where it was let go, the handle waits there.
 */
@Stable
class ShareChoice internal constructor(
    private val current: State<Float>, private val onChoose: State<(Float) -> Unit>, private val onStep: State<(Int) -> Unit>,
) : Slide {
    private class Reached(val place: Float, val from: Float)

    var held by mutableStateOf<Float?>(null)
        private set
    private var reached by mutableStateOf<Reached?>(null)

    override val share get() = held ?: reached?.takeIf { it.from == current.value }?.place ?: current.value
    override val stops get() = 0

    override fun moveTo(share: Double) {
        held = share.toFloat().coerceIn(0f, 1f)
    }

    /** What a key passes depends on what is shown, which the caller knows. */
    override fun step(direction: Int) = onStep.value(direction)

    override fun letGo() {
        val place = held ?: return
        reached = Reached(place, current.value)
        held = null
        onChoose.value(place)
    }

    override fun giveUp() {
        held = null
    }
}

/** [onChoose] is called once, when the finger is let go, and [onStep] with each press of an arrow key, with 1 or -1. */
@Composable
fun rememberShareChoice(share: Float, onChoose: (Float) -> Unit, onStep: (Int) -> Unit): ShareChoice {
    val current = rememberUpdatedState(share)
    val currentOnChoose = rememberUpdatedState(onChoose)
    val currentOnStep = rememberUpdatedState(onStep)
    return remember { ShareChoice(current, currentOnChoose, currentOnStep) }
}

/**
 * A place in the whole of something. While the handle is held, the [name] of the place under it stands above it. A
 * [mirrored] slider begins at the right. A screen reader hears the [state].
 */
@Composable
fun ShareSlider(choice: ShareChoice, label: String, state: String, name: String, modifier: Modifier = Modifier, mirrored: Boolean = false) = Layout(
    content = {
        Track(choice, label, state, mirrored = mirrored)
        if (choice.held != null && name.isNotEmpty()) {
            val colors = BaanderTheme.colors
            val shape = RoundedCornerShape(Radius.Md)
            // The slider says the same as its state.
            val surface = Modifier.clearAndSetSemantics {}.background(colors.popover, shape).border(1.dp, colors.border, shape).padding(horizontal = 10.dp, vertical = 6.dp)
            Text(name, TextRole.BodySm, surface, colors.popoverForeground, lines = 2)
        }
    },
    modifier,
) { parts, room ->
    val track = parts.first().measure(room)
    val bubble = parts.getOrNull(1)?.measure(Constraints(maxWidth = track.width))
    layout(track.width, track.height) {
        track.place(0, 0)
        if (bubble == null) return@layout
        val handle = track.width * if (mirrored) 1 - choice.share else choice.share
        val left = (handle - bubble.width / 2f).roundToInt().coerceIn(0, track.width - bubble.width)
        bubble.place(left, -bubble.height)
    }
}
