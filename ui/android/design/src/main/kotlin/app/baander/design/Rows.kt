package app.baander.design

import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.InteractionSource
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.toggleable
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.inset
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp

/** The form of an item's artwork: a cover, the picture of an artist, a poster, a still, the front page of an issue or the cover of a book or a podcast. */
enum class ArtworkShape(internal val ratio: Float, internal val rowSize: DpSize) {
    Square(1f, DpSize(44.dp, 44.dp)),
    Round(1f, DpSize(44.dp, 44.dp)),
    Poster(2f / 3f, DpSize(36.dp, 54.dp)),
    Wide(16f / 9f, DpSize(96.dp, 54.dp)),

    /** Its masthead runs to the edge of the page, so the place shows all of the page, and the surface of a card beside it. The same goes for a printed book. */
    FrontPage(2f / 3f, DpSize(36.dp, 54.dp)),

    /** It can be square or as tall as a printed book. The place shows all of it, and is as wide for each. */
    Book(1f, DpSize(44.dp, 44.dp)),
    ;

    /** What the place of the artwork shows where no artwork is. */
    internal val ground: Color
        @Composable get() = if (this == FrontPage) BaanderTheme.colors.card else BaanderTheme.colors.muted
}

/**
 * A song, an episode or another item in a list. [number] is its place on an album and [time] its length. The [subtitle]
 * makes room for the [subtitleEnd], which is never cut. Below them have a marked [passage], with the [swatch] of its color
 * beside the subtitle, and the [note] that somebody has written two lines each. A title whose end matters [wraps]. One that is not [enabled]
 * leads nowhere. Holding the row, or the Menu key, opens [menu]. Controls of the row itself stand at its [start]
 * and its [end]. The passage is in this [language], if that is known. What a screen reader says of the row is [spoken], or
 * otherwise all that stands in it.
 */
@Composable
fun ListRow(
    title: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    subtitleEnd: String? = null,
    swatch: HighlightColors? = null,
    passage: String? = null,
    note: String? = null,
    number: String? = null,
    time: String? = null,
    isPlaying: Boolean = false,
    isSelected: Boolean = false,
    menu: (@Composable () -> List<MenuItem>)? = null,
    shape: ArtworkShape = ArtworkShape.Square,
    wraps: Boolean = false,
    enabled: Boolean = true,
    language: String = "",
    spoken: AnnotatedString? = null,
    start: @Composable RowScope.() -> Unit = {},
    end: @Composable RowScope.() -> Unit = {},
    artwork: (@Composable BoxScope.() -> Unit)? = null,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val isFilled = interactions.isFilled(isSelected)
    val quiet = if (isFilled) colors.stateMutedForeground else colors.mutedForeground
    val accent = if (isFilled) colors.stateAccentText else colors.accentText
    val playing = stringResource(R.string.design_playing)
    val itemMenu = rememberItemMenu(menu)
    Row(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = if (BaanderTheme.form == Form.Tv) 44.dp else 56.dp)
            .then(if (enabled) Modifier.item(interactions, onClick, itemMenu) else Modifier)
            .semantics {
                if (isPlaying) stateDescription = playing
                if (isSelected) selected = true
            }
            .states(interactions, Look.of(colors, isSelected = isSelected))
            .padding(horizontal = 8.dp, vertical = 6.dp)
            .speaking(spoken),
        horizontalArrangement = Arrangement.spacedBy(12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        start()
        when {
            number == null -> Unit
            isPlaying -> PlayingBars(accent, Modifier.width(24.dp))
            else -> Text(number, TextRole.MonoSm, Modifier.widthIn(min = 24.dp), quiet, align = TextAlign.End)
        }
        if (artwork != null) {
            val form = if (shape == ArtworkShape.Round) CircleShape else RoundedCornerShape(Radius.Sm)
            Box(Modifier.size(shape.rowSize).clip(form).background(shape.ground), content = artwork)
        }
        Column(Modifier.weight(1f)) {
            Text(title, TextRole.Body, color = if (isPlaying) accent else if (enabled) colors.foreground else quiet, cut = !wraps)
            Row(verticalAlignment = Alignment.CenterVertically) {
                if (!subtitle.isNullOrEmpty()) Text(subtitle, TextRole.BodySm, Modifier.weight(1f, fill = false), quiet, cut = true)
                if (!subtitleEnd.isNullOrEmpty()) Text(subtitleEnd, TextRole.BodySm, color = quiet, cut = true)
                if (swatch != null) Swatch(swatch, 10.dp, Modifier.padding(start = 8.dp))
            }
            if (!passage.isNullOrEmpty()) PassageText(listOf(PassagePiece(passage, isMatch = false)), quiet, lines = 2, language = language)
            val noteColor = if (passage.isNullOrEmpty()) quiet else colors.foreground
            if (!note.isNullOrEmpty()) PassageText(listOf(PassagePiece(note, isMatch = false)), noteColor, lines = 2)
            itemMenu?.Show()
        }
        if (time != null) Text(time, TextRole.MonoSm, color = quiet)
        end()
    }
}

/** Marks the song that plays where its number would stand. */
@Composable
private fun PlayingBars(color: Color, modifier: Modifier) {
    Row(modifier.height(14.dp), Arrangement.spacedBy(2.dp, Alignment.End), Alignment.Bottom) {
        for (height in listOf(0.4f, 1f, 0.65f)) Box(Modifier.width(3.dp).fillMaxHeight(height).background(color))
    }
}

/** A line of the settings that leads to a page, or does something at once when [opens] is false. */
@Composable
fun SettingRow(
    title: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    icon: Lucide? = null,
    opens: Boolean = true,
) {
    val interactions = rememberInteractions()
    val press = Modifier.returnsHere().clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
    SettingFrame(title, subtitle, icon, interactions, modifier, press) {
        if (opens) Icon(Lucide.ChevronRight)
    }
}

/**
 * A setting that is on or off. The whole row switches it, unless there is more to it: then the text opens that with
 * [onOpen], and only the switch switches.
 */
@Composable
fun SwitchRow(
    title: String,
    checked: Boolean,
    onCheckedChange: (Boolean) -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    onOpen: (() -> Unit)? = null,
) {
    val interactions = rememberInteractions()
    if (onOpen != null) {
        Row(modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
            val open = Modifier.returnsHere().clickable(interactions, indication = null, role = Role.Button, onClick = onOpen)
            SettingFrame(title, subtitle, icon = null, interactions, Modifier.weight(1f), open) {}
            // As far from the edge as in a row that is one control.
            Switch(checked, onCheckedChange, title, Modifier.padding(horizontal = 8.dp))
        }
        return
    }
    val press = Modifier.toggleable(checked, interactions, indication = null, role = Role.Switch, onValueChange = onCheckedChange)
    SettingFrame(title, subtitle, icon = null, interactions, modifier, press) { SwitchMark(checked) }
}

@Composable
private fun SettingFrame(
    title: String,
    subtitle: String?,
    icon: Lucide?,
    interactions: InteractionSource,
    modifier: Modifier,
    press: Modifier,
    end: @Composable RowScope.() -> Unit,
) {
    val colors = BaanderTheme.colors
    Row(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = 60.dp)
            .then(press)
            .states(interactions, Look.of(colors))
            .padding(8.dp),
        horizontalArrangement = Arrangement.spacedBy(12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        if (icon != null) Icon(icon)
        Column(Modifier.weight(1f)) {
            Text(title, TextRole.Body)
            if (subtitle != null) {
                Text(subtitle, TextRole.BodySm, color = if (interactions.isFilled()) colors.stateMutedForeground else colors.mutedForeground)
            }
        }
        end()
    }
}

/** A switch without a text beside it, so [label] is its name for a screen reader. */
@Composable
fun Switch(checked: Boolean, onCheckedChange: (Boolean) -> Unit, label: String, modifier: Modifier = Modifier) {
    val interactions = rememberInteractions()
    Box(
        modifier
            .toggleable(checked, interactions, indication = null, role = Role.Switch, onValueChange = onCheckedChange)
            .semantics { contentDescription = label },
    ) {
        SwitchMark(checked, Modifier.states(interactions, Look.of(BaanderTheme.colors), radius = 16.dp))
    }
}

@Composable
private fun SwitchMark(checked: Boolean, modifier: Modifier = Modifier) {
    val colors = BaanderTheme.colors
    val moved by animateFloatAsState(if (checked) 1f else 0f, easeOut(), label = "switch")
    Box(
        modifier.size(52.dp, 32.dp).drawBehind {
            val line = 1.dp.toPx()
            drawRoundRect(if (checked) colors.primary else colors.secondary, cornerRadius = CornerRadius(size.height / 2))
            inset(line / 2) {
                val edge = if (checked) colors.primary else colors.inputBoundary
                drawRoundRect(edge, cornerRadius = CornerRadius(size.height / 2), style = Stroke(line))
            }
            val radius = 11.dp.toPx()
            drawCircle(
                if (checked) colors.primaryForeground else colors.mutedForeground,
                radius,
                Offset(5.dp.toPx() + radius + moved * 20.dp.toPx(), center.y),
            )
        },
    )
}

/** A color as a disc, with an [edge] that keeps it apart from a surface of the same color. */
@Composable
internal fun Swatch(color: Color, size: Dp, modifier: Modifier = Modifier, edge: Color = BaanderTheme.colors.inputBoundary) =
    Box(modifier.size(size).background(color, CircleShape).border(1.dp, edge, CircleShape))

/** The color of a highlight, as it is on white paper without its transparency. */
@Composable
internal fun Swatch(color: HighlightColors, size: Dp, modifier: Modifier = Modifier) = Swatch(color.fill.copy(alpha = 1f), size, modifier, color.line)

/** One of several options, of which one is chosen. An option that is a color shows it as its [swatch]. */
@Composable
fun RadioRow(
    label: String,
    isChosen: Boolean,
    onChoose: () -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    swatch: Color? = null,
    enabled: Boolean = true,
) {
    val interactions = rememberInteractions()
    val press = Modifier
        .alpha(if (enabled) 1f else DisabledAlpha)
        .selectable(isChosen, interactions, indication = null, enabled = enabled, role = Role.RadioButton, onClick = onChoose)
    OptionFrame(label, subtitle, isChosen, interactions, modifier.then(press), swatch)
}

/** One of several options, of which any number is chosen. */
@Composable
fun CheckRow(
    label: String,
    checked: Boolean,
    onCheckedChange: (Boolean) -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
) {
    val interactions = rememberInteractions()
    val press = Modifier.toggleable(checked, interactions, indication = null, role = Role.Checkbox, onValueChange = onCheckedChange)
    OptionFrame(label, subtitle, checked, interactions, modifier.then(press))
}

@Composable
private fun OptionFrame(
    label: String,
    subtitle: String?,
    isChosen: Boolean,
    interactions: MutableInteractionSource,
    modifier: Modifier,
    swatch: Color? = null,
) {
    val colors = BaanderTheme.colors
    val quiet = if (interactions.isFilled(isChosen)) colors.stateMutedForeground else colors.mutedForeground
    Row(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = if (subtitle == null) TouchSize else 60.dp)
            .states(interactions, Look.of(colors, isSelected = isChosen))
            .padding(horizontal = 12.dp, vertical = 8.dp),
        horizontalArrangement = Arrangement.spacedBy(12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        if (swatch != null) Swatch(swatch, 20.dp)
        Column(Modifier.weight(1f)) {
            Text(label, TextRole.Body)
            if (subtitle != null) Text(subtitle, TextRole.BodySm, color = quiet)
        }
        if (isChosen) Icon(Lucide.Check)
    }
}
