package app.baander.design

import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.luminance
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/**
 * The [buttons] for something that is chosen on a page, over the page and beside that place. Eight icons stand in one row
 * on a phone that is 404 dp wide, and seven on one of 360. Where some of them are words, as [hasWords] says, they take what
 * they need. A [problem] below them says why some of them are off.
 */
@Composable
fun FloatingBar(modifier: Modifier = Modifier, problem: String = "", hasWords: Boolean = false, buttons: @Composable () -> Unit) = Column(
    modifier
        // A press between two buttons is not one on the page below.
        .pointerInput(Unit) { detectTapGestures {} }
        .overlaySurface(RoundedCornerShape(Radius.Lg))
        .padding(2.dp)
        .widthIn(max = if (hasWords) Dp.Unspecified else TouchSize * 8),
) {
    FlowRow { buttons() }
    if (problem.isNotEmpty()) {
        val spoken = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
        Text(problem, TextRole.BodySm, spoken.padding(start = 12.dp, top = 4.dp, end = 12.dp, bottom = 8.dp), BaanderTheme.colors.popoverForeground)
    }
}

/** Something to read about a place on a page, over the page and beside that place. What it has no room for scrolls, but for its [action]. */
@Composable
fun FloatingCard(title: String, action: @Composable () -> Unit, modifier: Modifier = Modifier, content: @Composable ColumnScope.() -> Unit) {
    val colors = BaanderTheme.colors
    val shape = RoundedCornerShape(Radius.Lg)
    Column(
        modifier
            .semantics {
                paneTitle = title
                isTraversalGroup = true
            }
            .pointerInput(Unit) { detectTapGestures {} }
            .overlaySurface(shape, colors.card)
            .padding(16.dp),
        Arrangement.spacedBy(8.dp),
    ) {
        Column(Modifier.weight(1f, fill = false).verticalScroll(rememberScrollState()), Arrangement.spacedBy(8.dp), content = content)
        action()
    }
}

/** One of several colors of a highlight, of which at most one [isChosen]. [label] is its name for a screen reader. */
@Composable
fun ColorButton(color: HighlightColors, label: String, isChosen: Boolean, onClick: () -> Unit, modifier: Modifier = Modifier, enabled: Boolean = true) {
    val interactions = rememberInteractions()
    Box(
        modifier
            .size(TouchSize)
            .alpha(if (enabled) 1f else DisabledAlpha)
            .selectable(isChosen, interactions, indication = null, enabled = enabled, role = Role.RadioButton, onClick = onClick)
            .semantics { contentDescription = label }
            .states(interactions, Look.of(BaanderTheme.colors, isSelected = isChosen)),
        contentAlignment = Alignment.Center,
    ) {
        Swatch(color, 24.dp)
        if (isChosen) Icon(Lucide.Check, size = 16.dp, color = if (color.fill.copy(alpha = 1f).luminance() > 0.3f) Color.Black else Color.White, line = 3f)
    }
}
