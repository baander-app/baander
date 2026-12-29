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

/** A choice among the [count] pages of an issue. While a finger or a key holds the handle, [held] is the page under it. */
@Stable
class PageChoice internal constructor(private val page: State<Int>, private val count: Int, private val onChoose: State<(Int) -> Unit>) : Slide {
    var held by mutableStateOf<Int?>(null)
        private set

    /** The page that the handle has reached, or otherwise the open one. */
    val shown get() = held ?: page.value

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
fun rememberPageChoice(page: Int, count: Int, onChoose: (Int) -> Unit): PageChoice {
    val current = rememberUpdatedState(page)
    val currentOnChoose = rememberUpdatedState(onChoose)
    return remember(count) { PageChoice(current, count, currentOnChoose) }
}

/** The place of a page in its issue. An arrow key and a screen reader move by one page. */
@Composable
fun PageSlider(choice: PageChoice, label: String, state: String, modifier: Modifier = Modifier) = Track(choice, label, state, modifier)
