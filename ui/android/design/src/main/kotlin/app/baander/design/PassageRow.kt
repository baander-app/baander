package app.baander.design

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

/** A part of a passage. One that [isMatch] is what somebody has looked for. */
@Immutable
data class PassagePiece(val text: String, val isMatch: Boolean)

/**
 * A passage of a text with its [place], such as "Page 12", that leads there. The pieces are shown as they come, whatever
 * looks like markup in them. The place stands above the passage, or before it where a row [isWide].
 */
@Composable
fun PassageRow(
    place: String,
    pieces: List<PassagePiece>,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    isSelected: Boolean = false,
    isWide: Boolean = false,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val quiet = if (interactions.isFilled(isSelected)) colors.stateMutedForeground else colors.mutedForeground
    val row = modifier
        .fillMaxWidth()
        .defaultMinSize(minHeight = TouchSize)
        .returnsHere()
        .clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
        .semantics { if (isSelected) selected = true }
        .states(interactions, Look.of(colors, isSelected = isSelected))
        .padding(horizontal = 8.dp, vertical = 6.dp)
    if (isWide) {
        // "Page 100" has room, so the passages below each other begin in line.
        val width = with(LocalDensity.current) { 72.sp.toDp() }
        Row(row, Arrangement.spacedBy(16.dp)) {
            Text(place, TextRole.MonoSm, Modifier.widthIn(min = width).alignByBaseline())
            PassageText(pieces, quiet, Modifier.weight(1f).alignByBaseline())
        }
    } else {
        Column(row) {
            Text(place, TextRole.MonoSm)
            PassageText(pieces, quiet)
        }
    }
}
