package app.baander.tv

import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.Problem
import app.baander.core.Shown
import app.baander.core.WhileSeen
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.CardSkeleton
import app.baander.design.Shelf
import app.baander.design.Skeleton
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Tv
import app.baander.design.shelfWidth
import app.baander.library.keyOf
import app.baander.library.rangeOf
import app.baander.library.wide

/** What scrolls on a page begins and ends inside the margins that every TV shows. */
val PageSpace = PaddingValues(PageSides, Tv.SafeAreaVertical)

@Composable
fun Quiet(text: String, modifier: Modifier = Modifier) {
    if (text.isNotEmpty()) Text(text, TextRole.Body, modifier, BaanderTheme.colors.mutedForeground)
}

/** The title of a page, and at its right the ways to the whole library. */
@Composable
fun PageHead(title: String, ways: List<Pair<String, () -> Unit>> = emptyList()) =
    Row(Modifier.fillMaxWidth().heightIn(min = 44.dp), Arrangement.spacedBy(16.dp), Alignment.CenterVertically) {
        Text(title, TextRole.TitleLg, heading = true)
        // Large text needs more than the width that is left.
        Row(
            Modifier.weight(1f).horizontalScroll(rememberScrollState()).padding(4.dp),
            Arrangement.spacedBy(8.dp, Alignment.End),
        ) {
            for ((name, open) in ways) Button(name, open, Modifier.spot("to $name", Rank.Last), role = TextRole.BodySm)
        }
    }

/** A page that cannot show anything: why, and what to do. */
@Composable
fun TroublePage(text: String, onRetry: () -> Unit, onAnotherServer: (() -> Unit)? = null) = Box(Modifier.fillMaxSize().padding(PageSpace), Alignment.Center) {
    Column(Modifier.widthIn(max = 480.dp), Arrangement.spacedBy(20.dp), Alignment.CenterHorizontally) {
        Refusal(text)
        Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
            Button(stringResource(R.string.try_again), onRetry, Modifier.spot("again", Rank.First), ButtonKind.Primary)
            if (onAnotherServer != null) Button(stringResource(R.string.another_server), onAnotherServer, Modifier.spot("server"))
        }
    }
}

@Composable
fun NoLibraryPage(onCheck: () -> Unit) = Column(Modifier.padding(PageSpace).widthIn(max = 480.dp), Arrangement.spacedBy(12.dp)) {
    Text(stringResource(R.string.no_library_title), TextRole.TitleLg, heading = true)
    Quiet(stringResource(R.string.no_library_text))
    Button(stringResource(R.string.no_library_check), onCheck, Modifier.padding(top = 8.dp).spot("check", Rank.First), ButtonKind.Primary)
}

/** A page whose content is there, cannot be read, or is on its way. */
@Composable
fun Readable(isThere: Boolean, problem: Problem?, onRetry: () -> Unit, content: @Composable () -> Unit) = when {
    isThere -> content()
    problem != null -> TroublePage(problem.message, onRetry)
    else -> Skeleton(Modifier.padding(PageSpace))
}

/** The same for what is [shown]. When that cannot be read again it stays, and the page says so above it. */
@Composable
fun Readable(shown: Shown, content: @Composable () -> Unit) = Readable(shown.reading.isAnswered, shown.reading.failure, shown::retry) {
    Column(Modifier.fillMaxSize()) {
        shown.problem?.let { Box(Modifier.padding(top = Tv.SafeAreaVertical)) { PartProblem(it, shown::retry) } }
        Box(Modifier.weight(1f)) { content() }
    }
}

/**
 * A start page: rows of tiles under each other. One that has nothing leaves no gap, and one that cannot be read is named
 * once for all of them.
 */
@Composable
fun RowsPage(
    title: String,
    ways: List<Pair<String, () -> Unit>>,
    readings: List<Shown>,
    empty: String,
    hasSome: Boolean = readings.any { it.rows.isNotEmpty() },
    rows: LazyListScope.() -> Unit,
) {
    Following(*readings.toTypedArray())
    val failed = readings.filter { it.failure != null }
    val isReading = readings.any { it.reading.loading }
    val problem = failed.firstOrNull()?.failure
    val retry = { for (reading in failed) reading.retry() }
    if (problem != null && !hasSome) return TroublePage(problem.message, retry)
    LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(vertical = Tv.SafeAreaVertical)) {
        // While nothing is there, the ways to other pages would take the focus from the first tile.
        item("head") { Box(Modifier.padding(horizontal = PageSides)) { PageHead(title, if (isReading && !hasSome) emptyList() else ways) } }
        if (problem != null) item("problem") { PartProblem(problem, retry) }
        rows()
        if (!hasSome) {
            item("rest") {
                Box(Modifier.padding(PageSides, 12.dp)) { if (isReading) Skeleton() else Quiet(empty) }
            }
        }
    }
}

@Composable
private fun PartProblem(problem: Problem, onRetry: () -> Unit) =
    Row(Modifier.padding(PageSides, 8.dp), Arrangement.spacedBy(16.dp), Alignment.CenterVertically) {
        Refusal(problem.message, Modifier.weight(1f, fill = false))
        Button(stringResource(R.string.try_again), onRetry, Modifier.spot("again", Rank.Last))
    }

/** A row of [rows], if there are any. Its [tile] gets the name that it has as a place of the focus. */
fun LazyListScope.row(key: String, rows: List<Item>, title: @Composable () -> String, tile: @Composable (Item, Modifier) -> Unit) {
    if (rows.isEmpty()) return
    item(key) {
        Shelf(title()) {
            items(rows) { tile(it, Modifier.spot("$key ${it.id.ifEmpty { it.text("openId").ifEmpty { it.text("titleId") } }}")) }
        }
    }
}

/** Follows the parts of a [list] that a row shows, and those near them. */
@Composable
fun LongRow(list: LongList, title: String, key: String, tile: @Composable (Item, Modifier) -> Unit) {
    val state = rememberLazyListState()
    WhileSeen(list) { list.follow(snapshotFlow { rangeOf(state.layoutInfo.visibleItemsInfo.map { it.index }) }) }
    Shelf(title, state = state) {
        items(list.total ?: 0, ::keyOf) { index -> list[index]?.let { tile(it, Modifier.spot("$key ${it.id}")) } }
    }
}

/** The tiles of a [list], five in a row, under what the page has above them. */
@Composable
fun Grid(list: LongList, shape: ArtworkShape, empty: String, head: @Composable () -> Unit, tile: @Composable (Item, Modifier) -> Unit) {
    val state = rememberLazyGridState()
    WhileSeen(list) { list.follow(snapshotFlow { rangeOf(state.layoutInfo.visibleItemsInfo.map { it.index - 1 }) }) }
    val total = list.total
    LazyVerticalGrid(
        GridCells.FixedSize(shape.shelfWidth),
        Modifier.fillMaxSize(),
        state,
        PageSpace,
        verticalArrangement = Arrangement.spacedBy(20.dp),
        horizontalArrangement = Arrangement.spacedBy(16.dp),
    ) {
        wide {
            Column {
                head()
                list.problem?.let { PartProblem(it, list::retry) }
            }
        }
        if (total == null && list.problem == null) item { CardSkeleton(shape = shape) }
        if (total == 0) wide { Quiet(empty) }
        items(total ?: 0, ::keyOf) { index ->
            val item = list[index]
            if (item == null) CardSkeleton(shape = shape) else tile(item, Modifier.spot("row $index"))
        }
    }
}

/** The tiles of a list that the core gives whole. */
@Composable
fun WholeGrid(shown: Shown, empty: String, head: @Composable () -> Unit, tile: @Composable (Item, Modifier) -> Unit) {
    Following(shown)
    Readable(shown) {
        LazyVerticalGrid(
            GridCells.FixedSize(ArtworkShape.Square.shelfWidth),
            Modifier.fillMaxSize(),
            contentPadding = PageSpace,
            verticalArrangement = Arrangement.spacedBy(20.dp),
            horizontalArrangement = Arrangement.spacedBy(16.dp),
        ) {
            wide { head() }
            if (shown.rows.isEmpty()) wide { Quiet(empty) }
            items(shown.rows.size) { index -> tile(shown.rows[index], Modifier.spot("row $index")) }
        }
    }
}

/** The rows of a [list] under what the page has above them. */
@Composable
fun LongRows(list: LongList, empty: String, modifier: Modifier = Modifier, head: (@Composable () -> Unit)? = null, row: @Composable (Int, Item, Modifier) -> Unit) {
    val state = rememberLazyListState()
    WhileSeen(list) { list.follow(snapshotFlow { rangeOf(state.layoutInfo.visibleItemsInfo.map { it.index - 1 }) }) }
    val total = list.total
    LazyColumn(modifier.fillMaxSize(), state, RowSpace) {
        item("head") {
            Column(Modifier.padding(horizontal = RowSides)) {
                head?.invoke()
                list.problem?.let { PartProblem(it, list::retry) }
            }
        }
        if (total == null && list.problem == null) item("loading") { Skeleton() }
        if (total == 0) item("empty") { Quiet(empty, Modifier.padding(horizontal = RowSides)) }
        items(total ?: 0, ::keyOf) { index ->
            val item = list[index]
            if (item == null) Skeleton(Modifier.width(400.dp)) else row(index, item, Modifier.spot("row $index"))
        }
    }
}

/** How far the text of a row stands inside its edge. */
val RowSides = 8.dp

/** Rows reach over the text above them, so that theirs stands in line with it, and not over the margin of the TV. */
val RowSpace = PaddingValues(PageSides - RowSides, Tv.SafeAreaVertical, PageSides, Tv.SafeAreaVertical)
