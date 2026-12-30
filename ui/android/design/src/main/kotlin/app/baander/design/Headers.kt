package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.CircleShape
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import java.text.BreakIterator

/** The top of a page that a person chose from the bottom words or the sidebar, with the page's buttons in [end]. */
@Composable
fun PageHead(title: String, modifier: Modifier = Modifier, end: @Composable RowScope.() -> Unit = {}) {
    val isTablet = BaanderTheme.form == Form.Tablet
    Row(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = 56.dp)
            .padding(start = BaanderTheme.pageMargin, top = if (isTablet) 12.dp else 4.dp, end = BaanderTheme.pageMargin - 8.dp, bottom = 4.dp),
        horizontalArrangement = Arrangement.spacedBy(8.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        Text(title, TextRole.TitleLg, Modifier.weight(1f), heading = true)
        end()
    }
}

/** The top of a page that lies over another one, with the way back to it. A page whose content names it has no [title]. */
@Composable
fun BackBar(title: String?, onBack: () -> Unit, modifier: Modifier = Modifier, end: @Composable RowScope.() -> Unit = {}) = BackBar(onBack, modifier) {
    if (title == null) Spacer(Modifier.weight(1f)) else Text(title, TextRole.Subtitle, Modifier.weight(1f), cut = true, heading = true)
    end()
}

/** The same with everything beside the way back in [content]. */
@Composable
fun BackBar(onBack: () -> Unit, modifier: Modifier = Modifier, content: @Composable RowScope.() -> Unit) {
    Row(
        modifier.fillMaxWidth().defaultMinSize(minHeight = 52.dp).padding(start = 4.dp, end = 8.dp),
        horizontalArrangement = Arrangement.spacedBy(4.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        IconButton(Lucide.ChevronLeft, stringResource(R.string.design_back), onBack)
        content()
    }
}

/** Leads to what belongs to a person. It shows the first letter of their [name], and [label] is its own name for a screen reader. */
@Composable
fun PersonButton(name: String, label: String, onClick: () -> Unit, modifier: Modifier = Modifier) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    // The letter grows with the person's text size, and needs its room.
    val size = with(LocalDensity.current) { 32.sp.toDp() }.coerceIn(32.dp, TouchSize)
    Box(
        modifier
            .size(TouchSize)
            .returnsHere()
            .clickable(interactions, indication = null, role = Role.Button, onClick = onClick)
            .semantics { contentDescription = label }
            .states(interactions, Look.of(colors)),
        contentAlignment = Alignment.Center,
    ) {
        Box(Modifier.size(size).background(colors.secondary, CircleShape), contentAlignment = Alignment.Center) {
            Text(initialOf(name), TextRole.BodySm, Modifier.clearAndSetSemantics {}, colors.secondaryForeground)
        }
    }
}

/** The first character as a person sees it, which can be more than one of Kotlin's. */
internal fun initialOf(name: String): String {
    val text = name.trim()
    val characters = BreakIterator.getCharacterInstance().apply { setText(text) }
    val end = characters.next()
    return if (end == BreakIterator.DONE) "" else text.substring(0, end).uppercase()
}
