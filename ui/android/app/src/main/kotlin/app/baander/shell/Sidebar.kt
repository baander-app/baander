package app.baander.shell

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Lucide
import app.baander.design.SidebarEntry
import app.baander.design.SidebarLevel
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.Kind
import app.baander.library.Place
import app.baander.library.Section
import app.baander.start.Logo

/**
 * The places of an account along the side of a tablet: search, its [kinds] with the [sections][sectionsOf] of the open one, and the
 * settings. [onKind] opens a kind where it was left.
 */
@Composable
fun Sidebar(
    kinds: List<Kind>,
    sectionsOf: (Kind) -> List<Section>,
    place: Place,
    isInSettings: Boolean,
    onKind: (Kind) -> Unit,
    onSection: (Kind, Section) -> Unit,
    onSettings: () -> Unit,
) {
    val open = place.kindAmong(kinds)
    val scroll = rememberScrollState()
    val line = BaanderTheme.colors.border
    Column(
        Modifier
            .fillMaxHeight()
            .background(BaanderTheme.colors.sidebar)
            .windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Start + WindowInsetsSides.Vertical))
            .width(224.dp)
            .padding(8.dp)
            .selectableGroup()
            // A screen reader reads it before the page, and not line by line with that.
            .semantics { isTraversalGroup = true },
    ) {
        Column(Modifier.weight(1f).verticalScroll(scroll)) {
            Row(Modifier.padding(start = 8.dp, top = 8.dp, end = 8.dp, bottom = 12.dp), Arrangement.spacedBy(10.dp), Alignment.CenterVertically) {
                Logo(size = 28.dp)
                Text(stringResource(R.string.app_name), TextRole.Subtitle)
            }
            if (Kind.Search in kinds) {
                SidebarEntry(
                    stringResource(Kind.Search.title),
                    { onKind(Kind.Search) },
                    isCurrent = open == Kind.Search && !isInSettings,
                    icon = Lucide.Search,
                )
            }
            for (kind in kinds - Kind.Search) {
                val isOpen = kind == open
                SidebarEntry(stringResource(kind.title), { onKind(kind) }, level = if (isOpen) SidebarLevel.OpenKind else SidebarLevel.Kind)
                if (!isOpen) continue
                val sections = sectionsOf(kind)
                for (section in sections) {
                    SidebarEntry(
                        stringResource(section.title),
                        { onSection(kind, section) },
                        level = SidebarLevel.Section,
                        isCurrent = section == place.sectionAmong(sections, kind) && !isInSettings,
                    )
                }
            }
        }
        // The line tells that more entries lie below.
        Box(Modifier.drawBehind { if (scroll.canScrollForward) drawRect(line, size = Size(size.width, 1.dp.toPx())) }) {
            SidebarEntry(stringResource(R.string.account_and_settings), onSettings, level = SidebarLevel.Apart, isCurrent = isInSettings)
        }
    }
}
