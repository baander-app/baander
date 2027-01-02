package app.baander.reading

import androidx.compose.foundation.hoverable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.collectIsHoveredAsState
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.platform.LocalAccessibilityManager
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.dp
import app.baander.core.parametersOf
import app.baander.design.Button
import app.baander.design.Ribbon
import app.baander.design.RibbonButton
import app.baander.viewing.Controls
import app.baander.viewing.keepsThere
import kotlin.math.roundToInt
import kotlinx.coroutines.delay
import kotlinx.serialization.json.JsonObject

/**
 * The corner of a page in sight, for its ribbon: [number] is that of the page, and its place is the [sheet] in the window. Where it
 * [is a button][isButton], that can do what the one in the upper bar does for the same page, which is a [repetition][isRepeated].
 */
internal class RibbonCorner(
    val number: Int, val isSet: Boolean, val label: String, val isAtLeft: Boolean, val isButton: Boolean, val isRepeated: Boolean, val sheet: Density.() -> IntRect,
)

private fun Density.ribbonOf(corner: RibbonCorner, width: Int, covered: Dp): Offset? = ribbonOf(corner.sheet(this), width.toFloat(), corner.isAtLeft, covered)

/**
 * Where the corner is in pages that are so [wide][width], in dp, for the client core. It is the one below the [upper bar][upperBar]
 * also while that is away, because the outline of a new bookmark comes with the bar.
 */
internal fun RibbonCorner.placeIn(density: Density, width: Int, upperBar: Dp): JsonObject? = with(density) {
    val ribbon = ribbonOf(this@placeIn, width, upperBar) ?: return null
    val edge = if (isAtLeft) ribbon.x - Ribbon.Inset.toPx() else ribbon.x + (Ribbon.Size.width + Ribbon.Inset).toPx()
    parametersOf("page" to number, "x" to edge.toDp().value, "y" to ribbon.y.toDp().value)
}

/**
 * Takes the press at the corner of each page that has a button there, in front of the tap that turns. They belong to the
 * [controls]. A mouse is [near] the corner of the page with this number.
 */
@Composable
internal fun RibbonButtons(corners: List<RibbonCorner>, near: Int?, covered: () -> Dp, onPress: (Int) -> Unit, controls: Controls, modifier: Modifier) = Layout(
    content = {
        for (corner in corners) key(corner.number) {
            RibbonButton(corner.label, corner.isSet, corner.number == near, { onPress(corner.number) }, Modifier.keepsThere(controls), isRepeated = corner.isRepeated)
        }
    },
    modifier.fillMaxSize(),
) { buttons, window ->
    val drawn = buttons.map { it.measure(Constraints()) }
    layout(window.maxWidth, window.maxHeight) {
        for ((button, corner) in drawn.zip(corners)) {
            val at = ribbonOf(corner, window.maxWidth, covered()) ?: continue
            button.place((at.x - (button.width - Ribbon.Size.width.toPx()) / 2).roundToInt(), at.y.roundToInt())
        }
    }
}

/** What is offered beside the ribbon of a new bookmark: a [label], for so long as a [rest] in milliseconds. */
internal class NoteOffer(val corner: RibbonCorner, val label: String, val rest: Long)

/**
 * The button for the note of a bookmark that was just set, towards the middle of its page. It stands below the place of the
 * [upper bar][upperBar] also while that is away, and stays there when it comes.
 */
@Composable
internal fun NoteOfferButton(offer: NoteOffer, upperBar: Dp, onPress: () -> Unit, onEnd: () -> Unit, modifier: Modifier) {
    val accessibility = LocalAccessibilityManager.current
    val end by rememberUpdatedState(onEnd)
    val interactions = remember { MutableInteractionSource() }
    val isMouseThere by interactions.collectIsHoveredAsState()
    var hasFocus by remember { mutableStateOf(false) }
    val isUsed by rememberUpdatedState(isMouseThere || hasFocus)
    LaunchedEffect(offer.corner.number) {
        delay(accessibility?.calculateRecommendedTimeoutMillis(offer.rest, containsText = true, containsControls = true) ?: offer.rest)
        while (isUsed) delay(ASK_AGAIN)
        end()
    }
    Layout(
        { OverPages(Modifier.hoverable(interactions).onFocusChanged { hasFocus = it.hasFocus }) { Button(offer.label, onPress) } },
        modifier.fillMaxSize(),
    ) { buttons, window ->
        val button = buttons.single().measure(Constraints(maxWidth = window.maxWidth))
        layout(window.maxWidth, window.maxHeight) {
            val at = ribbonOf(offer.corner, window.maxWidth, upperBar) ?: return@layout
            val gap = 8.dp.roundToPx()
            val left = if (offer.corner.isAtLeft) at.x.roundToInt() + Ribbon.Size.width.roundToPx() + gap else at.x.roundToInt() - gap - button.width
            button.place(left.coerceIn(0, (window.maxWidth - button.width).coerceAtLeast(0)), at.y.roundToInt() + 4.dp.roundToPx())
        }
    }
}

private const val ASK_AGAIN = 1_000L
