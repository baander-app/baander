package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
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

/** Draws a ribbon with [topLeft] as its corner. It is [scale] times as large as on a page of the reader. */
fun DrawScope.drawRibbon(topLeft: Offset, fill: Color, edge: Color, scale: Float = 1f) {
    val ribbon = ribbonAt(topLeft, scale)
    drawPath(ribbon, edge, style = Stroke(2.dp.toPx(), join = StrokeJoin.Round))
    drawPath(ribbon, fill)
}

/** The place of one that is not there yet. It shows on white and on black paper, and the page through it. */
private fun DrawScope.drawFaintRibbon(topLeft: Offset, fill: Color, line: Color) {
    val ribbon = ribbonAt(topLeft, scale = 1f)
    drawPath(ribbon, fill, alpha = 0.45f)
    drawPath(ribbon, fill, style = Stroke(4.dp.toPx(), join = StrokeJoin.Round))
    drawPath(ribbon, line, style = Stroke(2.dp.toPx(), join = StrokeJoin.Round))
}

/**
 * Sets or removes the bookmark of a page at the corner where its ribbon hangs, which the page draws below this while the
 * bookmark [isSet]. Without one a faint ribbon says where it would be.
 */
@Composable
fun RibbonButton(label: String, isSet: Boolean, onClick: () -> Unit, modifier: Modifier = Modifier) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    Box(
        modifier
            .size(TouchSize)
            .returnsHere()
            .clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
            .semantics { contentDescription = label }
            // The page shows through in every state.
            .states(interactions, Look.of(colors).copy(hover = Color.Transparent, pressed = Color.Transparent), ringOffset = -Ring.Width)
            .drawBehind { if (!isSet) drawFaintRibbon(Offset((size.width - Ribbon.Size.width.toPx()) / 2, 0f), colors.background, colors.foreground) },
    )
}

/**
 * A page of a publication among the others: a small picture in the proportions of the page, [aspect] wide by high, over its
 * [number]. [label] is its name for a screen reader. A page that [isMarked] has the ribbon of a bookmark.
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
        Box(
            Modifier
                .fillMaxWidth()
                .aspectRatio(aspect)
                .drawBehind { drawRect(colors.border, Offset(-1.dp.toPx(), -1.dp.toPx()), Size(size.width + 2.dp.toPx(), size.height + 2.dp.toPx())) }
                .background(colors.muted)
                .drawWithContent {
                    drawContent()
                    val width = (Ribbon.Size.width + Ribbon.Inset) * TILE_SCALE
                    if (isMarked) drawRibbon(Offset(size.width - width.toPx(), 0f), colors.primary, colors.background, TILE_SCALE)
                },
            content = picture,
        )
        val quiet = if (interactions.isFilled(isSelected)) colors.stateMutedForeground else colors.mutedForeground
        Text(number, TextRole.MonoSm, Modifier.clearAndSetSemantics {}, if (isSelected) colors.foreground else quiet)
    }
}

private const val TILE_SCALE = 0.6f
