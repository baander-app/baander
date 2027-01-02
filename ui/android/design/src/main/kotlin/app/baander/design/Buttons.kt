package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.focusable
import androidx.compose.foundation.gestures.PressGestureScope
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.hoverable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.PressInteraction
import androidx.compose.foundation.interaction.collectIsFocusedAsState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.Immutable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.layout
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.disabled
import androidx.compose.ui.semantics.onClick
import androidx.compose.ui.semantics.role
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.offset

/** The least size of everything that a finger presses. */
internal val TouchSize = 48.dp

/** A remote needs no room for a finger. */
private val TvControlHeight = 44.dp

private val ControlHeight: Dp
    @Composable get() = if (BaanderTheme.form == Form.Tv) TvControlHeight else TouchSize

/** How far a control takes presses beyond the place that it is drawn in. */
@Immutable
internal data class Reach(val above: Dp, val below: Dp) {
    val both get() = above + below

    companion object {
        val None = Reach(0.dp, 0.dp)
    }
}

internal val LocalReach = staticCompositionLocalOf { Reach.None }

/** The height of a bar in a window that is too low for one in which everything is as high as a finger needs. */
val LowBarHeight = 44.dp

/** The controls in [content] stand in a bar of [LowBarHeight]. What a finger needs beyond that they take from the page beside it. */
@Composable
fun InLowBar(isAtTop: Boolean, content: @Composable () -> Unit) {
    val missing = TouchSize - LowBarHeight
    val reach = if (isAtTop) Reach(0.dp, missing) else Reach(missing, 0.dp)
    CompositionLocalProvider(LocalReach provides reach, content = content)
}

internal const val DisabledAlpha = 0.45f

enum class ButtonKind {
    /** The one action that the page is for. */
    Primary,
    Secondary,

    /** Ends or removes something. */
    Destructive,

    /** Leads elsewhere and has no surface. */
    Link,
}

@Composable
fun Button(
    label: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    kind: ButtonKind = ButtonKind.Secondary,
    icon: Lucide? = null,
    enabled: Boolean = true,
    role: TextRole = if (BaanderTheme.form == Form.Tv) TextRole.Body else TextRole.BodySm,
) {
    val reach = LocalReach.current
    ButtonFrame(label, onClick, modifier, kind, icon, enabled, role, height = ControlHeight - reach.both, sides = 20.dp, reach)
}

/**
 * A button among the words of a bar. Where the bar has no room for all of it, its [label] ends in an ellipsis and what
 * follows that, the [end], stays whole. The [name] of what it leads to stands in a line below.
 */
@Composable
fun BarButton(label: String, onClick: () -> Unit, modifier: Modifier = Modifier, end: String = "", name: String = "") {
    val reach = LocalReach.current
    ButtonFrame(
        label, onClick, modifier, ButtonKind.Link, null, true, TextRole.BodySm, height = ControlHeight - reach.both, sides = 12.dp, reach, end, name, isCut = true,
    )
}

/** The button inside a notice. It is drawn 40 dp high and takes presses on 48, since the page below would get the others. */
@Composable
internal fun SmallButton(label: String, onClick: () -> Unit, modifier: Modifier = Modifier) {
    ButtonFrame(label, onClick, modifier, ButtonKind.Secondary, null, true, TextRole.BodySm, height = 40.dp, sides = 14.dp, Reach(4.dp, 4.dp))
}

/** Goes so much further up and down than the place that it takes. */
internal fun Modifier.reaching(reach: Reach): Modifier = if (reach == Reach.None) this else layout { measurable, constraints ->
    val above = reach.above.roundToPx()
    val over = above + reach.below.roundToPx()
    // A least height of its own counts only where nothing asks for one.
    val least = if (constraints.minHeight == 0) 0 else constraints.minHeight + over
    val control = measurable.measure(constraints.offset(vertical = over).copy(minHeight = least))
    layout(control.width, control.height - over) { control.place(0, -above) }
}

/** Draws nothing where a control only takes presses. */
internal fun Modifier.within(reach: Reach): Modifier = padding(top = reach.above, bottom = reach.below)

@Composable
private fun ButtonFrame(
    label: String,
    onClick: () -> Unit,
    modifier: Modifier,
    kind: ButtonKind,
    icon: Lucide?,
    enabled: Boolean,
    role: TextRole,
    height: Dp,
    sides: Dp,
    reach: Reach,
    end: String = "",
    name: String = "",
    isCut: Boolean = false,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val filled = interactions.isFilled()
    val look = when (kind) {
        ButtonKind.Primary -> Look.of(colors, rest = colors.primary).copy(hover = colors.primaryHover, pressed = colors.primaryPressed)
        ButtonKind.Secondary -> Look.of(colors, rest = colors.secondary)
        ButtonKind.Destructive, ButtonKind.Link -> Look.of(colors)
    }
    val content = when (kind) {
        ButtonKind.Primary -> colors.primaryForeground
        ButtonKind.Secondary -> colors.secondaryForeground
        ButtonKind.Destructive -> if (filled) colors.stateDestructive else colors.destructive
        ButtonKind.Link -> if (filled) colors.stateAccentText else colors.accentText
    }
    Row(
        modifier
            .alpha(if (enabled) 1f else DisabledAlpha)
            .reaching(reach)
            .returnsHere()
            .clickable(interactions, indication = null, enabled = enabled, role = Role.Button, onClick = onClick)
            // A screen reader would pause between the two parts.
            .then(if (end.isEmpty()) Modifier else Modifier.semantics { contentDescription = label + end })
            .within(reach)
            .defaultMinSize(TouchSize, height)
            .states(interactions, look)
            .padding(horizontal = sides, vertical = if (name.isEmpty()) 8.dp else 0.dp),
        horizontalArrangement = if (isCut) Arrangement.Start else Arrangement.spacedBy(8.dp, Alignment.CenterHorizontally),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        if (icon != null) Icon(icon, size = 18.dp, color = content, solid = icon.isSolid)
        val weight = if (kind == ButtonKind.Link) role.weight else 600
        if (name.isNotEmpty()) {
            Column(Modifier.weight(1f, fill = false)) {
                Text(label, role, color = content, weight = weight, cut = true)
                Text(name, TextRole.Caption, color = if (filled) colors.stateMutedForeground else colors.mutedForeground, cut = true)
            }
            return@Row
        }
        Text(label, role, if (isCut) Modifier.weight(1f, fill = false) else Modifier, content, weight, if (isCut) TextAlign.Start else TextAlign.Center, cut = isCut)
        if (end.isNotEmpty()) Text(end, role, color = content, weight = weight)
    }
}

/** Play and pause are filled where they start or stop something. */
private val Lucide.isSolid get() = this == Lucide.Play || this == Lucide.Pause

/**
 * A button that shows only its icon, so [label] is its name for a screen reader. One that switches something is given
 * its state in [on]: it then has the selected fill and a dot. What is set can stand beside the icon as a [value], which the
 * label says too.
 */
@Composable
fun IconButton(
    icon: Lucide,
    label: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    on: Boolean? = null,
    solid: Boolean = false,
    enabled: Boolean = true,
    value: String? = null,
) {
    val colors = BaanderTheme.colors
    val isTv = BaanderTheme.form == Form.Tv
    val interactions = rememberInteractions()
    val isOn = on == true
    val color = if (isOn) colors.stateAccentText else colors.foreground
    val reach = LocalReach.current
    Box(
        modifier
            .alpha(if (enabled) 1f else DisabledAlpha)
            .reaching(reach)
            .then(
                when {
                    value != null -> Modifier.defaultMinSize(TouchSize, TouchSize)
                    isTv -> Modifier.size(60.dp, TvControlHeight)
                    else -> Modifier.size(TouchSize)
                },
            )
            .returnsHere()
            .press(interactions, on, enabled, onClick)
            .semantics { contentDescription = label }
            .within(reach)
            .states(interactions, Look.of(colors, rest = if (isTv) colors.secondary else Color.Transparent, isSelected = isOn)),
        contentAlignment = Alignment.Center,
    ) {
        if (value == null) {
            Icon(icon, color = color, solid = solid)
        } else {
            Row(Modifier.padding(horizontal = 12.dp), Arrangement.spacedBy(8.dp), Alignment.CenterVertically) {
                Icon(icon, color = color, solid = solid)
                Text(value, TextRole.BodySm, Modifier.clearAndSetSemantics {}, color, weight = 600)
            }
        }
        if (isOn) OnMark(color)
    }
}

/**
 * An [IconButton] on a surface of its own, over pages that a finger turns without it. Somebody who uses a keyboard or a screen
 * reader always finds it. It shows while it has the focus or is [asked for][isAsked], and is [there][whenShown] for a finger or a
 * mouse only then.
 */
@Composable
fun QuietButton(
    icon: Lucide, label: String, onClick: () -> Unit, isAsked: Boolean, modifier: Modifier = Modifier, enabled: Boolean = true, whenShown: Modifier = Modifier,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val isFocused by interactions.collectIsFocusedAsState()
    val isShown = isAsked || isFocused
    val press by rememberUpdatedState(onClick)
    val shape = RoundedCornerShape(Radius.Md)
    Box(
        modifier
            .size(TouchSize)
            .semantics {
                role = Role.Button
                contentDescription = label
                if (!enabled) disabled()
                onClick {
                    if (enabled) press()
                    enabled
                }
            }
            .onKeyEvent { event ->
                val isPress = event.key == Key.Enter || event.key == Key.NumPadEnter || event.key == Key.DirectionCenter
                if (isPress && event.type == KeyEventType.KeyDown && event.nativeKeyEvent.repeatCount == 0) press()
                isPress
            }
            .focusable(enabled, interactions)
            .then(
                // `clickable` would take a finger from the page also where nothing shows.
                if (!isShown) Modifier else whenShown.hoverable(interactions, enabled)
                    .pointerInput(interactions, enabled) { detectTapGestures(onPress = { if (enabled) showPress(interactions, it) }) { if (enabled) press() } },
            )
            .drawWithContent { if (isShown) drawContent() }
            .background(colors.card, shape)
            .border(1.dp, colors.border, shape)
            .states(interactions, Look.of(colors)),
        contentAlignment = Alignment.Center,
    ) {
        Icon(icon, color = if (enabled) colors.foreground else colors.foreground.copy(alpha = DisabledAlpha))
    }
}

private suspend fun PressGestureScope.showPress(interactions: MutableInteractionSource, at: Offset) {
    val press = PressInteraction.Press(at)
    interactions.emit(press)
    interactions.emit(if (tryAwaitRelease()) PressInteraction.Release(press) else PressInteraction.Cancel(press))
}

/** Skips so many [seconds] of a book or an episode, which stand inside the round arrow. [isBack] turns it to the left. */
@Composable
fun SkipButton(seconds: Int, isBack: Boolean, label: String, onClick: () -> Unit, modifier: Modifier = Modifier, enabled: Boolean = true) {
    val interactions = rememberInteractions()
    Box(
        modifier
            .alpha(if (enabled) 1f else DisabledAlpha)
            .size(TouchSize)
            .press(interactions, on = null, enabled, onClick)
            .semantics { contentDescription = label }
            .states(interactions, Look.of(BaanderTheme.colors)),
        contentAlignment = Alignment.Center,
    ) {
        Icon(if (isBack) Lucide.RotateCcw else Lucide.RotateCw, size = 28.dp, line = 1.5f)
        // It belongs to the icon, so it keeps its size at a larger text size, as icons do.
        val fixed = Density(LocalDensity.current.density, fontScale = 1f)
        CompositionLocalProvider(LocalDensity provides fixed) {
            Text("$seconds", TextRole.Caption, Modifier.clearAndSetSemantics {}.offset(y = 1.dp), weight = 600)
        }
    }
}

/** The dot of something that is on, because one of the accents has no hue. */
@Composable
private fun BoxScope.OnMark(color: Color) =
    Box(Modifier.align(Alignment.BottomCenter).offset(y = (-7).dp).size(3.dp).background(color, CircleShape))

/** A word that switches something [on] and off, and shows which as an [IconButton] does. */
@Composable
fun ToggleButton(label: String, on: Boolean, onClick: () -> Unit, modifier: Modifier = Modifier) = WordButton(label, label, onClick, modifier, on)

/** A [word] in a bar that does what an [IconButton] does, with its whole [name] for a screen reader. */
@Composable
fun WordButton(word: String, name: String, onClick: () -> Unit, modifier: Modifier = Modifier, on: Boolean? = null, enabled: Boolean = true) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val isOn = on == true
    val color = if (isOn) colors.stateAccentText else colors.foreground
    val reach = LocalReach.current
    Box(
        modifier
            .alpha(if (enabled) 1f else DisabledAlpha)
            .reaching(reach)
            .defaultMinSize(TouchSize, TouchSize)
            .returnsHere()
            .press(interactions, on, enabled, onClick)
            .then(if (name == word) Modifier else Modifier.semantics { contentDescription = name })
            .within(reach)
            .states(interactions, Look.of(colors, isSelected = isOn)),
        contentAlignment = Alignment.Center,
    ) {
        Text(word, TextRole.BodySm, Modifier.padding(horizontal = 12.dp, vertical = 8.dp), color, weight = 600)
        if (isOn) OnMark(color)
    }
}

/** One of a few options beside each other, of which one [isChosen]. An option that is a color shows it as its [swatch]. */
@Composable
fun OptionButton(label: String, isChosen: Boolean, onChoose: () -> Unit, modifier: Modifier = Modifier, swatch: Color? = null) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val color = if (isChosen) colors.stateAccentText else colors.foreground
    Box(
        modifier
            .defaultMinSize(TouchSize, TouchSize)
            .selectable(isChosen, interactions, indication = null, role = Role.RadioButton, onClick = onChoose)
            .states(interactions, Look.of(colors, rest = colors.secondary, isSelected = isChosen)),
        // Swatches below each other stand in line.
        contentAlignment = if (swatch == null) Alignment.Center else Alignment.CenterStart,
    ) {
        Row(Modifier.padding(horizontal = 12.dp, vertical = 8.dp), Arrangement.spacedBy(8.dp), Alignment.CenterVertically) {
            if (swatch != null) Swatch(swatch, 16.dp)
            Text(label, TextRole.BodySm, color = color, weight = 600)
        }
        if (isChosen) OnMark(color)
    }
}

private fun Modifier.press(
    interactions: MutableInteractionSource,
    on: Boolean?,
    enabled: Boolean,
    onClick: () -> Unit,
): Modifier = if (on == null) {
    clickable(interactions, indication = null, enabled = enabled, role = Role.Button, onClick = onClick)
} else {
    toggleable(on, interactions, indication = null, enabled = enabled, role = Role.Switch) { onClick() }
}

/** Play or pause, on a surface of its own. The [large] one stands among a player's buttons, the small one in the strip. */
@Composable
fun PlayButton(playing: Boolean, onClick: () -> Unit, modifier: Modifier = Modifier, large: Boolean = true) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val label = stringResource(if (playing) R.string.design_pause else R.string.design_play)
    Box(
        modifier
            .size(if (large) DpSize(64.dp, 56.dp) else DpSize(TouchSize, TouchSize))
            .clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
            .semantics { contentDescription = label }
            .states(interactions, Look.of(colors, rest = colors.secondary)),
        contentAlignment = Alignment.Center,
    ) {
        Icon(if (playing) Lucide.Pause else Lucide.Play, solid = true)
    }
}
