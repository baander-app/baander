package app.baander.design

import androidx.compose.foundation.background
import androidx.compose.foundation.focusGroup
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.relocation.BringIntoViewRequester
import androidx.compose.foundation.relocation.bringIntoViewRequester
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.alpha
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.focus.FocusDirection
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusProperties
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp

/**
 * The sections of an open kind, or the parts of a panel. Those that do not fit beside the others go on in another row. On a
 * TV they stay in one, which scrolls as the focus moves along it, and the open one is in view.
 */
@Composable
fun Tabs(labels: List<String>, current: Int, onSelect: (Int) -> Unit, modifier: Modifier = Modifier) {
    // A screen reader reads all rows before it comes to what stands beside them.
    val place = Modifier.padding(horizontal = BaanderTheme.pageMargin - 8.dp).selectableGroup().semantics { isTraversalGroup = true }
    if (BaanderTheme.form != Form.Tv) {
        FlowRow(modifier.fillMaxWidth().then(place)) {
            labels.forEachIndexed { index, label ->
                Box {
                    // The open word is bolder and so wider. Every word has that room, so that none changes its row when another opens.
                    Text(label, TextRole.BodySm, Modifier.defaultMinSize(TouchSize, TouchSize).padding(10.dp, 8.dp).alpha(0f).clearAndSetSemantics {}, weight = 600)
                    TabWord(label, index == current, { onSelect(index) }, Modifier.matchParentSize())
                }
            }
        }
        return
    }
    Row(modifier.fillMaxWidth().horizontalScroll(rememberScrollState()).then(place)) {
        labels.forEachIndexed { index, label ->
            val view = remember { BringIntoViewRequester() }
            if (index == current) LaunchedEffect(Unit) { view.bringIntoView() }
            TabWord(label, index == current, { onSelect(index) }, Modifier.bringIntoViewRequester(view))
        }
    }
}

@Composable
private fun TabWord(label: String, isCurrent: Boolean, onSelect: () -> Unit, modifier: Modifier = Modifier) = Word(label, isCurrent, onSelect, modifier) {
    Box(Modifier.matchParentSize().padding(horizontal = 10.dp)) { Line(Modifier.align(Alignment.BottomCenter).offset(y = (-6).dp).fillMaxWidth()) }
}

/**
 * The kinds of media along the bottom of a phone, as words. They share one row while every word fits. With many kinds or
 * at a large text size they take as many rows as it needs, so that none is cut.
 */
@Composable
fun BottomWords(words: List<String>, current: Int, onSelect: (Int) -> Unit, modifier: Modifier = Modifier) {
    Layout(
        content = {
            words.forEachIndexed { index, word ->
                // Six words fit into one row of a phone that is 360 dp wide.
                Word(word, index == current, { onSelect(index) }, sides = 6.dp) {
                    Line(Modifier.align(Alignment.BottomCenter).offset(y = (-7).dp).width(24.dp))
                }
            }
        },
        modifier.fillMaxWidth().padding(horizontal = 4.dp).selectableGroup(),
    ) { measurables, constraints ->
        val width = constraints.maxWidth
        val needs = measurables.map { it.maxIntrinsicWidth(Constraints.Infinity) }
        val rows = rowsOf(needs, width).map { row ->
            // Columns of one width, unless a long word needs some of what the others leave.
            val equal = width / row.size
            val spare = (width - row.sumOf { needs[it] }).coerceAtLeast(0) / row.size
            val isEqual = row.all { needs[it] <= equal }
            row.map { index ->
                val column = if (isEqual) equal else (needs[index] + spare).coerceAtMost(width)
                measurables[index].measure(Constraints.fixedWidth(column))
            }
        }
        val heights = rows.map { row -> row.maxOf { it.height } }
        layout(width, heights.sum()) {
            var y = 0
            rows.forEachIndexed { index, row ->
                var x = 0
                row.forEach { word ->
                    word.placeRelative(x, y)
                    x += word.width
                }
                y += heights[index]
            }
        }
    }
}

/** Which words stand in each row: in as few rows as possible, with the same number in each while that fits. */
private fun rowsOf(needs: List<Int>, width: Int): List<List<Int>> {
    val filled = mutableListOf(mutableListOf<Int>())
    for (index in needs.indices) {
        val row = filled.last()
        if (row.isEmpty() || row.sumOf { needs[it] } + needs[index] <= width) row += index else filled += mutableListOf(index)
    }
    val even = needs.indices.chunked((needs.size + filled.size - 1) / filled.size)
    return if (even.all { row -> row.sumOf { needs[it] } <= width }) even else filled
}

/** What stays along the lower edge of a phone under every page: the [BottomWords], and above them what plays. */
@Composable
fun Dock(modifier: Modifier = Modifier, content: @Composable ColumnScope.() -> Unit) {
    val colors = BaanderTheme.colors
    val line = Modifier.drawBehind { drawRect(colors.border, size = Size(size.width, 1.dp.toPx())) }
    Column(modifier.fillMaxWidth().background(colors.card).then(line).padding(top = 1.dp), content = content)
}

/** A word that opens something, with [mark] drawn in it while that is open. */
@Composable
private fun Word(
    label: String,
    isCurrent: Boolean,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    sides: Dp = 10.dp,
    mark: @Composable BoxScope.() -> Unit,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val color = when {
        isCurrent -> colors.foreground
        interactions.isFilled() -> colors.stateMutedForeground
        else -> colors.mutedForeground
    }
    Box(
        modifier
            .defaultMinSize(TouchSize, TouchSize)
            .selectable(isCurrent, interactions, indication = null, role = Role.Tab, onClick = onClick)
            .states(interactions, Look.of(colors)),
        contentAlignment = Alignment.Center,
    ) {
        Text(label, TextRole.BodySm, Modifier.padding(sides, 8.dp), color, if (isCurrent) 600 else 500, TextAlign.Center, cut = true)
        if (isCurrent) mark()
    }
}

@Composable
private fun Line(modifier: Modifier) {
    Box(modifier.height(2.dp).background(BaanderTheme.colors.accentText, RoundedCornerShape(1.dp)))
}

/** What a [SidebarEntry] is: a kind of media, the kind whose sections are shown, one of those sections, or a place apart from the media. */
enum class SidebarLevel { Kind, OpenKind, Section, Apart }

/** An entry of a tablet's sidebar. The page that is shown has [isCurrent]. */
@Composable
fun SidebarEntry(
    label: String,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    level: SidebarLevel = SidebarLevel.Kind,
    isCurrent: Boolean = false,
    icon: Lucide? = null,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val color = when {
        isCurrent || level == SidebarLevel.OpenKind -> colors.foreground
        interactions.isFilled() -> colors.stateMutedForeground
        else -> colors.mutedForeground
    }
    Row(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = TouchSize)
            .selectable(isCurrent, interactions, indication = null, role = Role.Tab, onClick = onClick)
            .states(interactions, Look.of(colors, isSelected = isCurrent))
            .padding(start = if (level == SidebarLevel.Section) 28.dp else 12.dp, end = 12.dp),
        horizontalArrangement = Arrangement.spacedBy(10.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        if (icon != null) Icon(icon, color = color)
        Text(
            label,
            if (level == SidebarLevel.Section || level == SidebarLevel.Apart) TextRole.BodySm else TextRole.Body,
            color = color,
            weight = if (level == SidebarLevel.OpenKind) 600 else 500,
        )
    }
}

/**
 * The places of the TV app. Focus that comes from the page lands on the open entry, whichever entry is nearest. A page
 * can give the focus to any entry through its one of the [places].
 */
@Composable
fun TvRail(
    entries: List<String>,
    current: Int,
    onSelect: (Int) -> Unit,
    modifier: Modifier = Modifier,
    places: List<FocusRequester> = remember(entries.size) { List(entries.size) { FocusRequester() } },
) {
    Column(
        modifier
            .width(150.dp)
            .focusProperties { onEnter = { if (requestedFocusDirection != FocusDirection.Enter) places[current].requestFocus() } }
            .focusGroup()
            .selectableGroup()
            .verticalScroll(rememberScrollState())
            .padding(vertical = 4.dp),
        verticalArrangement = Arrangement.spacedBy(4.dp),
    ) {
        entries.forEachIndexed { index, label ->
            TvRailEntry(label, index == current, { onSelect(index) }, Modifier.focusRequester(places[index]))
        }
    }
}

@Composable
private fun TvRailEntry(label: String, isCurrent: Boolean, onClick: () -> Unit, modifier: Modifier) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    Box(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = 42.dp)
            .selectable(isCurrent, interactions, indication = null, role = Role.Tab, onClick = onClick)
            .states(interactions, Look.of(colors, isSelected = isCurrent).copy(selected = colors.muted)),
        contentAlignment = Alignment.CenterStart,
    ) {
        if (isCurrent) {
            val bar = Modifier.drawBehind { drawRect(colors.accentText, size = Size(2.dp.toPx(), size.height)) }
            Box(Modifier.matchParentSize().clip(RoundedCornerShape(Radius.Md)).then(bar))
        }
        Text(label, TextRole.Body, Modifier.padding(horizontal = 16.dp, vertical = 4.dp), if (isCurrent) colors.foreground else colors.mutedForeground)
    }
}
