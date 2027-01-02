package app.baander.design

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Immutable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp

/** A part of a passage. One that [isMatch] is what somebody has looked for. */
@Immutable
data class PassagePiece(val text: String, val isMatch: Boolean)

/**
 * A passage of a text with its [place], such as "Page 12", that leads there. The pieces are shown as they come, whatever
 * looks like markup in them. The place stands above the passage, or before it where a row [isWide]. At most so many [lines]
 * of the passage are shown. Something that is marked in a color has its [swatch] beside the place, and a [note] below the
 * passage. A place that is a name and no number has the type of a name in its [role]. What stands [beside] it is a picture.
 * Holding the row, or the Menu key, opens [menu].
 */
@Composable
fun PassageRow(
    place: String,
    pieces: List<PassagePiece>,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    isSelected: Boolean = false,
    isWide: Boolean = false,
    lines: Int = Int.MAX_VALUE,
    swatch: HighlightColors? = null,
    note: String = "",
    role: TextRole = TextRole.MonoSm,
    beside: (@Composable () -> Unit)? = null,
    menu: (@Composable () -> List<MenuItem>)? = null,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val itemMenu = rememberItemMenu(menu)
    val quiet = if (interactions.isFilled(isSelected)) colors.stateMutedForeground else colors.mutedForeground
    val row = modifier
        .fillMaxWidth()
        .defaultMinSize(minHeight = TouchSize)
        .item(interactions, onClick, itemMenu)
        .semantics { if (isSelected) selected = true }
        .states(interactions, Look.of(colors, isSelected = isSelected))
        .padding(horizontal = 8.dp, vertical = 6.dp)
    if (isWide) {
        // "Page 100" has room, so the passages below each other begin in line.
        val width = with(LocalDensity.current) { 72.sp.toDp() }
        Row(row, Arrangement.spacedBy(16.dp)) {
            Text(place, TextRole.MonoSm, Modifier.widthIn(min = width).alignByBaseline())
            PassageText(pieces, quiet, Modifier.weight(1f).alignByBaseline(), lines)
            itemMenu?.Show()
        }
    } else if (beside != null) {
        Row(row, Arrangement.spacedBy(12.dp), Alignment.CenterVertically) {
            beside()
            Text(place, role)
            itemMenu?.Show()
        }
    } else {
        Column(row, Arrangement.Center) {
            Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
                Text(place, role)
                if (swatch != null) Swatch(swatch, 10.dp)
            }
            if (pieces.isNotEmpty()) PassageText(pieces, quiet, lines = lines)
            if (note.isNotEmpty()) PassageText(listOf(PassagePiece(note, isMatch = false)), colors.foreground, lines = lines)
            itemMenu?.Show()
        }
    }
}
