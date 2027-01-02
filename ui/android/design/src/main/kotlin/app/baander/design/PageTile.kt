package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.interaction.collectIsFocusedAsState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.focus.focusProperties
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.StrokeJoin
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp

/** The sign of a bookmark on a page: a ribbon with a notch at its lower end. */
object Ribbon {
    val Size = DpSize(20.dp, 32.dp)
    internal val Notch = 8.dp

    /** How far it is from the outer edge of its page. */
    val Inset = 12.dp
}

private fun DrawScope.ribbonAt(topLeft: Offset, scale: Float): Path {
    val size = Size(Ribbon.Size.width.toPx(), Ribbon.Size.height.toPx()) * scale
    return Path().apply {
        moveTo(topLeft.x, topLeft.y)
        lineTo(topLeft.x + size.width, topLeft.y)
        lineTo(topLeft.x + size.width, topLeft.y + size.height)
        lineTo(topLeft.x + size.width / 2, topLeft.y + size.height - Ribbon.Notch.toPx() * scale)
        lineTo(topLeft.x, topLeft.y + size.height)
        close()
    }
}

/**
 * Draws a ribbon with [topLeft] as its corner. It is [scale] times as large as on a page of the reader. That of a bookmark with a
 * note has three lines of [writing] in this color.
 */
fun DrawScope.drawRibbon(topLeft: Offset, fill: Color, edge: Color, writing: Color? = null, scale: Float = 1f) {
    val ribbon = ribbonAt(topLeft, scale)
    drawPath(ribbon, edge, style = Stroke(2.dp.toPx(), join = StrokeJoin.Round))
    drawPath(ribbon, fill)
    if (writing == null) return
    for ((index, end) in Lines.withIndex()) {
        fun at(x: Float) = topLeft + Offset(x.dp.toPx(), (8 + 5 * index).dp.toPx()) * scale
        drawLine(writing, at(5.5f), at(end), 2.dp.toPx() * scale, StrokeCap.Round)
    }
}

/** Where the lines of writing end, in dp. */
private val Lines = listOf(14.5f, 14.5f, 11f)

/** The place of one that is not there yet, as its outline, so that it covers nothing of the page. It shows on white and on black paper. */
private fun DrawScope.drawPlaceOfRibbon(topLeft: Offset, line: Color, edge: Color) {
    val ribbon = ribbonAt(topLeft, scale = 1f)
    drawPath(ribbon, edge, style = Stroke(4.dp.toPx(), join = StrokeJoin.Round))
    drawPath(ribbon, line, style = Stroke(1.5.dp.toPx(), join = StrokeJoin.Round))
}

/**
 * Takes the press at the corner of a page where the ribbon of its bookmark hangs, which the page draws below this while the
 * bookmark [isSet]. Without one an outline says where it would be, to a mouse that [is near][isNear] and for the focus. At all
 * other times it would only lie over the number of the page. One that [isRepeated] does what a button elsewhere does, which is
 * enough for the keys and for a screen reader.
 */
@Composable
fun RibbonButton(label: String, isSet: Boolean, isNear: Boolean, onClick: () -> Unit, modifier: Modifier = Modifier, isRepeated: Boolean = false) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val hasFocus by interactions.collectIsFocusedAsState()
    Box(
        modifier
            .size(TouchSize)
            .returnsHere()
            .focusProperties { canFocus = !isRepeated }
            .then(if (isRepeated) Modifier.clearAndSetSemantics {} else Modifier)
            .clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
            .semantics { contentDescription = label }
            // The page shows through in every state.
            .states(interactions, Look.of(colors).copy(hover = Color.Transparent, pressed = Color.Transparent), ringOffset = -Ring.Width)
            .drawBehind { if (!isSet && (isNear || hasFocus)) drawPlaceOfRibbon(Offset((size.width - Ribbon.Size.width.toPx()) / 2, 0f), colors.foreground, colors.background) },
    )
}

/**
 * A page of a publication among the others: a small picture in the proportions of the page, [aspect] wide by high, over its
 * [number]. [label] is its name for a screen reader. A page that [isMarked] has the ribbon of a bookmark, with writing on it where
 * that [has a note][hasNote].
 */
@Composable
fun PageTile(
    number: String,
    label: String,
    aspect: Float,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    isSelected: Boolean = false,
    isMarked: Boolean = false,
    hasNote: Boolean = false,
    picture: @Composable BoxScope.() -> Unit,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    Column(
        modifier
            .fillMaxWidth()
            .returnsHere()
            .clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
            .semantics {
                contentDescription = label
                if (isSelected) selected = true
            }
            .states(interactions, Look.of(colors, isSelected = isSelected))
            .padding(start = 8.dp, top = 8.dp, end = 8.dp, bottom = 4.dp),
        Arrangement.spacedBy(4.dp),
        Alignment.CenterHorizontally,
    ) {
        SmallPage(
            aspect,
            Modifier.fillMaxWidth().drawWithContent {
                drawContent()
                val width = (Ribbon.Size.width + Ribbon.Inset) * TILE_SCALE
                if (isMarked) drawRibbon(Offset(size.width - width.toPx(), 0f), colors.primary, colors.background, colors.primaryForeground.takeIf { hasNote }, TILE_SCALE)
            },
            picture,
        )
        val quiet = if (interactions.isFilled(isSelected)) colors.stateMutedForeground else colors.mutedForeground
        Text(number, TextRole.MonoSm, Modifier.clearAndSetSemantics {}, if (isSelected) colors.foreground else quiet)
    }
}

private const val TILE_SCALE = 0.6f

/** The small [picture] of a page in its proportions, [aspect] wide by high. Until it is there the place shows its own surface. */
@Composable
fun SmallPage(aspect: Float, modifier: Modifier = Modifier, picture: @Composable BoxScope.() -> Unit) {
    val colors = BaanderTheme.colors
    Box(
        modifier
            .aspectRatio(aspect)
            .drawBehind { drawRect(colors.border, Offset(-1.dp.toPx(), -1.dp.toPx()), Size(size.width + 2.dp.toPx(), size.height + 2.dp.toPx())) }
            .background(colors.muted),
        content = picture,
    )
}
