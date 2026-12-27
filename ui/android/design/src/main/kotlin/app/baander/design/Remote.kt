package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp

/** A key of the keyboard that a remote types with. */
@Composable
fun Key(label: String, onClick: () -> Unit, modifier: Modifier = Modifier) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    Box(
        modifier
            .defaultMinSize(38.dp, 38.dp)
            .clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
            .states(interactions, Look.of(colors, rest = colors.secondary), Radius.Sm),
        contentAlignment = Alignment.Center,
    ) {
        Text(label, TextRole.Body, color = colors.secondaryForeground, cut = true)
    }
}

/**
 * Somebody who shares a TV. [note] says under the name what they are asked for, with its [icon]. While several are
 * chosen together, [isChosen] says whether this one is among them.
 */
@Composable
fun PersonTile(
    name: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    note: String? = null,
    icon: Lucide? = null,
    isChosen: Boolean? = null,
    menu: (@Composable () -> List<MenuItem>)? = null,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val itemMenu = rememberItemMenu(menu)
    val quiet = if (interactions.isFilled(isChosen == true)) colors.stateMutedForeground else colors.mutedForeground
    Column(
        modifier
            .width(Tv.TileWidth)
            .item(interactions, onClick, itemMenu)
            .semantics { if (isChosen != null) selected = isChosen }
            .states(interactions, Look.of(colors, isSelected = isChosen == true), Radius.Xl)
            .padding(12.dp),
        verticalArrangement = Arrangement.spacedBy(10.dp),
        horizontalAlignment = Alignment.CenterHorizontally,
    ) {
        Box(Modifier.size(90.dp).background(colors.secondary, CircleShape), contentAlignment = Alignment.Center) {
            Text(initialOf(name), TextRole.Hero, Modifier.clearAndSetSemantics {}, colors.secondaryForeground)
        }
        Text(name, TextRole.Body, align = TextAlign.Center, cut = true)
        if (note != null) {
            val mark = @Composable { if (icon != null) Icon(icon, size = 18.dp, color = quiet) }
            // Beside large text the icon would leave too little room for a word, and some words need all of the tile.
            if (LocalDensity.current.fontScale > 1.3f) {
                mark()
                Text(note, TextRole.Caption, color = quiet, align = TextAlign.Center)
            } else {
                Row(horizontalArrangement = Arrangement.spacedBy(5.dp), verticalAlignment = Alignment.CenterVertically) {
                    mark()
                    Text(note, TextRole.BodySm, color = quiet)
                }
            }
        }
        itemMenu?.Show()
    }
}

/** A station on a TV. It has no picture, so its letter stands beside its name. */
@Composable
fun StationTile(
    name: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    subtitle: String? = null,
    isPlaying: Boolean = false,
    menu: (@Composable () -> List<MenuItem>)? = null,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val itemMenu = rememberItemMenu(menu)
    val quiet = if (interactions.isFilled()) colors.stateMutedForeground else colors.mutedForeground
    val playing = stringResource(R.string.design_playing)
    Row(
        modifier
            .width(ArtworkShape.Wide.shelfWidth)
            .item(interactions, onClick, itemMenu)
            .semantics { if (isPlaying) stateDescription = playing }
            .states(interactions, Look.of(colors, rest = colors.card), Radius.Lg)
            .padding(horizontal = 16.dp, vertical = 14.dp),
        horizontalArrangement = Arrangement.spacedBy(12.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Box(Modifier.size(48.dp).clip(RoundedCornerShape(Radius.Md))) { InitialMark(name) }
        Column(Modifier.weight(1f)) {
            Text(name, TextRole.Body, color = if (isPlaying) colors.accentText else colors.cardForeground, cut = true)
            if (!subtitle.isNullOrEmpty()) Text(subtitle, TextRole.BodySm, color = quiet, cut = true)
        }
        itemMenu?.Show()
    }
}
