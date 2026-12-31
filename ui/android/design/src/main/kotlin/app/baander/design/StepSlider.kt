package app.baander.design

import androidx.compose.runtime.Composable
import androidx.compose.runtime.Stable
import androidx.compose.runtime.State
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import kotlin.math.roundToInt

/** A choice among [count] steps, such as the pages of an issue, from 1 on. While a finger or a key holds the handle, [held] is the step under it. */
@Stable
class StepChoice internal constructor(private val step: State<Int>, private val count: Int, private val onChoose: State<(Int) -> Unit>) : Slide {
    var held by mutableStateOf<Int?>(null)
        private set

    /** The step that the handle has reached, or otherwise the present one. */
    val shown get() = held ?: step.value

    override val share get() = if (count > 1) (shown - 1f) / (count - 1) else 0f
    override val stops get() = (count - 2).coerceAtLeast(0)

    override fun moveTo(share: Double) = hold(1 + (share * (count - 1)).roundToInt())
    override fun step(direction: Int) = hold(shown + direction)

    private fun hold(wanted: Int) {
        held = wanted.coerceIn(1, count)
    }

    override fun letGo() {
        val reached = held ?: return
        held = null
        onChoose.value(reached)
    }

    override fun giveUp() {
        held = null
    }
}

/** [onChoose] is called once, when the finger or the key is let go. */
@Composable
fun rememberStepChoice(step: Int, count: Int, onChoose: (Int) -> Unit): StepChoice {
    val current = rememberUpdatedState(step)
    val currentOnChoose = rememberUpdatedState(onChoose)
    return remember(count) { StepChoice(current, count, currentOnChoose) }
}

/** The place of a step among all of them. An arrow key and a screen reader move by one. The first step of a [mirrored] slider is at the right. */
@Composable
fun StepSlider(choice: StepChoice, label: String, state: String, modifier: Modifier = Modifier, mirrored: Boolean = false) =
    Track(choice, label, state, modifier, mirrored = mirrored)
