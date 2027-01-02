package app.baander.design

import androidx.compose.animation.core.Animatable
import androidx.compose.foundation.IndicationNodeFactory
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.indication
import androidx.compose.foundation.interaction.FocusInteraction
import androidx.compose.foundation.interaction.HoverInteraction
import androidx.compose.foundation.interaction.InteractionSource
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.PressInteraction
import androidx.compose.foundation.interaction.collectIsFocusedAsState
import androidx.compose.foundation.interaction.collectIsHoveredAsState
import androidx.compose.foundation.interaction.collectIsPressedAsState
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.State
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Shape
import androidx.compose.ui.graphics.drawscope.ContentDrawScope
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.node.CompositionLocalConsumerModifierNode
import androidx.compose.ui.node.DelegatableNode
import androidx.compose.ui.node.DrawModifierNode
import androidx.compose.ui.node.currentValueOf
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.zIndex
import kotlinx.coroutines.launch

/** Whether the controls lie on a page, which can have any color. Their rings have an edge in the color of the background then. */
private val LocalIsOnPaper = staticCompositionLocalOf { false }

/** The controls in [content] lie on a page of something that is read. */
@Composable
fun OnPaper(content: @Composable () -> Unit) = CompositionLocalProvider(LocalIsOnPaper provides true, content = content)

/** The surface of a control in each of its states. */
@Immutable
internal data class Look(
    val rest: Color,
    val hover: Color,
    val pressed: Color,
    val selected: Color,
    val isSelected: Boolean,
    val ring: Color,
    val ringEdge: Color = Color.Transparent,
) {
    companion object {
        /** The state fills over [rest]. */
        fun of(colors: Palette, rest: Color = Color.Transparent, isSelected: Boolean = false) =
            Look(rest, colors.hover, colors.pressed, colors.selected, isSelected, colors.ring, colors.background)
    }
}

/**
 * Draws every state of every control: the fill for pressed, selected and hovered, and the ring for focused. The [look]
 * is a state, because a changed factory would get a new node, which does not know that its control has the focus.
 */
internal data class StateIndication(
    private val radius: Dp,
    private val look: State<Look>,
    private val ringOffset: Dp = Ring.Offset,
) : IndicationNodeFactory {
    override fun create(interactionSource: InteractionSource): DelegatableNode =
        StateNode(interactionSource, radius, look, ringOffset)
}

private class StateNode(
    private val interactions: InteractionSource,
    private val radius: Dp,
    private val look: State<Look>,
    private val ringOffset: Dp,
) : Modifier.Node(), DrawModifierNode, CompositionLocalConsumerModifierNode {
    private var presses by mutableIntStateOf(0)
    private var focuses by mutableIntStateOf(0)
    private val hover = Animatable(0f)

    override fun onAttach() {
        coroutineScope.launch {
            interactions.interactions.collect { interaction ->
                when (interaction) {
                    is PressInteraction.Press -> presses++
                    is PressInteraction.Release, is PressInteraction.Cancel -> presses--
                    is FocusInteraction.Focus -> focuses++
                    is FocusInteraction.Unfocus -> focuses--
                    is HoverInteraction.Enter -> launch { hover.animateTo(1f, easeOut(Durations.Hover)) }
                    is HoverInteraction.Exit -> launch { hover.animateTo(0f, easeOut(Durations.Hover)) }
                }
            }
        }
    }

    override fun ContentDrawScope.draw() {
        val look = look.value
        val corner = radius.toPx()
        val fill = when {
            presses > 0 -> look.pressed
            look.isSelected -> look.selected
            else -> look.rest
        }
        drawRoundRect(fill, cornerRadius = CornerRadius(corner))
        if (presses == 0 && !look.isSelected) {
            drawRoundRect(look.hover, cornerRadius = CornerRadius(corner), alpha = hover.value)
        }
        drawContent()
        // An element under an open menu keeps the focus of its own window.
        if (focuses > 0 && currentValueOf(LocalWindowInfo).isWindowFocused) {
            val edge = if (currentValueOf(LocalIsOnPaper)) look.ringEdge else Color.Transparent
            drawRing(Rect(Offset.Zero, size), look.ring, edge, ringOffset, corner)
        }
    }
}

/**
 * A ring so far [outside] of a [place], or inside where that is negative. It has an [edge] as wide as itself on both sides, unless
 * that is transparent.
 */
fun DrawScope.drawRing(place: Rect, color: Color, edge: Color, outside: Dp = Ring.Offset, corner: Float = 0f) {
    val line = Ring.Width.toPx()
    val distance = outside.toPx() + line / 2
    val around = place.inflate(distance)
    val corners = CornerRadius(maxOf(0f, corner + distance))
    if (edge != Color.Transparent) drawRoundRect(edge, around.topLeft, around.size, corners, Stroke(3 * line))
    drawRoundRect(color, around.topLeft, around.size, corners, Stroke(line))
}

/** Gives a control its states. The focused one lies above its neighbours, whose fills would cover the ring. */
@Composable
internal fun Modifier.states(
    interactions: InteractionSource,
    look: Look,
    radius: Dp = Radius.Md,
    ringOffset: Dp = Ring.Offset,
): Modifier {
    val current = rememberUpdatedState(look)
    val focused by interactions.collectIsFocusedAsState()
    return zIndex(if (focused) 1f else 0f)
        .indication(interactions, remember(radius, ringOffset) { StateIndication(radius, current, ringOffset) })
}

/** A line of 1 dp around a surface, with the content inside it. */
internal fun Modifier.edge(color: Color, shape: Shape): Modifier = border(1.dp, color, shape).padding(1.dp)

/** Whether one of the three state fills lies under the text, which then takes the state's text colors. */
@Composable
internal fun InteractionSource.isFilled(isSelected: Boolean = false): Boolean {
    val pressed by collectIsPressedAsState()
    val hovered by collectIsHoveredAsState()
    return isSelected || pressed || hovered
}

/** Where a control's interactions come from. The screenshot tests put controls into a state through it. */
internal val LocalInteractions = staticCompositionLocalOf<() -> MutableInteractionSource> { ::MutableInteractionSource }

@Composable
internal fun rememberInteractions(): MutableInteractionSource {
    val create = LocalInteractions.current
    return remember(create) { create() }
}

/**
 * A press on something as large as the window, which [label] says. Its ring lies inside its edge, and is there only while
 * it [showsFocus].
 */
@Composable
fun Modifier.pressedAsWhole(label: String, showsFocus: Boolean, onPress: () -> Unit): Modifier {
    val interactions = rememberInteractions()
    val none = Color.Transparent
    val look = Look(none, none, none, none, isSelected = false, ring = if (showsFocus) BaanderTheme.colors.ring else none)
    return clickable(interactions, indication = null, onClickLabel = label, role = Role.Button, onClick = onPress)
        .states(interactions, look, radius = 0.dp, ringOffset = -Ring.Width)
}
