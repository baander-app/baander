package app.baander.library

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.grid.GridItemSpan
import androidx.compose.foundation.lazy.grid.LazyGridItemScope
import androidx.compose.foundation.lazy.grid.LazyGridScope
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.Problem
import app.baander.core.WhileSeen
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.CardGrid
import app.baander.design.CardSkeleton
import app.baander.design.EmptyState
import app.baander.design.ErrorState
import app.baander.design.Notice
import app.baander.design.Skeleton
import app.baander.design.Space

/** Rows reach over the margin of the page, so that their text stands in line with it while their fill does not. */
val rowPadding: PaddingValues
    @Composable get() = PaddingValues(start = BaanderTheme.pageMargin - Space.Sm, top = 8.dp, end = BaanderTheme.pageMargin - Space.Sm, bottom = Space.Xl)

/** A page or a section that has nothing to show yet, or cannot be read. Everything else is its [content]. */
@Composable
fun Readable(isThere: Boolean, problem: Problem?, onRetry: () -> Unit, content: @Composable () -> Unit) = when {
    isThere -> content()
    problem != null -> Box(Modifier.fillMaxSize().padding(BaanderTheme.pageMargin), Alignment.Center) {
        ErrorState(problem.message, stringResource(R.string.try_again), onRetry)
    }
    else -> Skeleton(Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp))
}

@Composable
fun Nothing(text: String, action: String? = null, onAction: () -> Unit = {}) =
    EmptyState(text, Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = Space.Md), action, onAction)

/** One row or card stays the same item for its whole life in a list, so that its picture is not read again. */
internal fun keyOf(index: Int) = "row $index"

/**
 * The rows of a [list], with what stands above them in [head]. A part of the list that could not be read says so over
 * the page.
 */
@Composable
fun LongRows(
    list: LongList,
    empty: @Composable () -> Unit,
    state: LazyListState = rememberLazyListState(),
    head: (@Composable () -> Unit)? = null,
    row: @Composable (Int, Item) -> Unit,
) {
    val above = if (head == null) 0 else 1
    WhileSeen(list) {
        list.follow(snapshotFlow { state.layoutInfo.visibleItemsInfo.map { it.index - above }.let { rangeOf(it) } })
    }
    val total = list.total
    Readable(total != null || head != null, list.problem, list::retry) {
        if (total == 0 && head == null) return@Readable empty()
        Box(Modifier.fillMaxSize()) {
            LazyColumn(Modifier.fillMaxSize(), state, rowPadding) {
                if (head != null) item("head") { head() }
                if (total == null) item("loading") { Skeleton() }
                items(total ?: 0, ::keyOf) { index ->
                    val item = list[index]
                    Box(Modifier.padding(bottom = 2.dp)) { if (item == null) Skeleton() else row(index, item) }
                }
            }
            PartProblem(list, Modifier.align(Alignment.BottomCenter))
        }
    }
}

/** The cards of a [list], with what stands above them in [head]. */
@Composable
fun LongCards(
    list: LongList,
    shape: ArtworkShape,
    empty: @Composable () -> Unit,
    state: LazyGridState = rememberLazyGridState(),
    head: (@Composable LazyGridItemScope.() -> Unit)? = null,
    card: @Composable (Item) -> Unit,
) {
    val above = if (head == null) 0 else 1
    WhileSeen(list) {
        list.follow(snapshotFlow { state.layoutInfo.visibleItemsInfo.map { it.index - above }.let { rangeOf(it) } })
    }
    val total = list.total
    Readable(total != null || head != null, list.problem, list::retry) {
        if (total == 0 && head == null) return@Readable empty()
        Box(Modifier.fillMaxSize()) {
            CardGrid(shape, Modifier.fillMaxSize(), state) {
                if (head != null) wide(head)
                if (total == null) item { CardSkeleton(shape = shape) }
                if (total == 0) wide { empty() }
                items(total ?: 0, ::keyOf) { index -> list[index]?.let { card(it) } ?: CardSkeleton(shape = shape) }
            }
            PartProblem(list, Modifier.align(Alignment.BottomCenter))
        }
    }
}

/** Something as wide as the page in a grid of cards. */
fun LazyGridScope.wide(content: @Composable LazyGridItemScope.() -> Unit) = item(span = { GridItemSpan(maxLineSpan) }, content = content)

internal fun rangeOf(indexes: List<Int>): IntRange = (indexes.minOrNull() ?: 0).coerceAtLeast(0)..(indexes.maxOrNull() ?: 0).coerceAtLeast(0)

@Composable
private fun PartProblem(list: LongList, modifier: Modifier) {
    val problem = list.problem ?: return
    Column(modifier.fillMaxWidth().padding(8.dp)) {
        Notice(problem.message, isError = true, action = stringResource(R.string.try_again), onAction = list::retry)
    }
}
