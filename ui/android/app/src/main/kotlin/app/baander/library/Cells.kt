package app.baander.library

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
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
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.compositionLocalOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.Problem
import app.baander.core.Shown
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
import app.baander.start.outdented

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

/** The same for what is [shown]. When that cannot be read again it stays, and the page says so over it. */
@Composable
fun Readable(vararg shown: Shown, content: @Composable () -> Unit) {
    val retry = { shown.filter { it.failure != null }.forEach(Shown::retry) }
    Readable(shown.all { it.reading.isAnswered }, shown.firstNotNullOfOrNull { it.reading.failure }, retry) {
        val problem = shown.firstNotNullOfOrNull { it.problem }
        Box(Modifier.fillMaxSize()) {
            CompositionLocalProvider(LocalHasProblem provides (problem != null)) { Column(Modifier.fillMaxSize()) { content() } }
            ProblemOver(problem, retry)
        }
    }
}

/** A page says already that something could not be read, and a list on it need not. */
private val LocalHasProblem = compositionLocalOf { false }

/** Why something that is there could not be read again, over the lower edge of the page. */
@Composable
fun BoxScope.ProblemOver(problem: Problem?, onRetry: () -> Unit) {
    if (problem == null || LocalHasProblem.current) return
    Column(Modifier.align(Alignment.BottomCenter).fillMaxWidth().padding(8.dp)) {
        Notice(problem.message, isError = true, action = stringResource(R.string.try_again), onAction = onRetry)
    }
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
    FollowSeen(list, above) { state.layoutInfo.visibleItemsInfo.map { it.index } }
    val total = list.total
    val isWaiting = isWaiting(total == null) { state.firstVisibleItemIndex > 0 }
    Readable(total != null || head != null && !isWaiting, list.problem, list::retry) {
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
            ProblemOver(list.problem, list::retry)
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
    FollowSeen(list, above) { state.layoutInfo.visibleItemsInfo.map { it.index } }
    val total = list.total
    val isWaiting = isWaiting(total == null) { state.firstVisibleItemIndex > 0 }
    Readable(total != null || head != null && !isWaiting, list.problem, list::retry) {
        if (total == 0 && head == null) return@Readable empty()
        Box(Modifier.fillMaxSize()) {
            CardGrid(shape, Modifier.fillMaxSize(), state) {
                if (head != null) wide(head)
                if (total == null) item { CardSkeleton(shape = shape) }
                // What says that has a margin of its own.
                if (total == 0) wide { Box(Modifier.outdented(BaanderTheme.pageMargin)) { empty() } }
                items(total ?: 0, ::keyOf) { index -> list[index]?.let { card(it) } ?: CardSkeleton(shape = shape) }
            }
            ProblemOver(list.problem, list::retry)
        }
    }
}

/** Something as wide as the page in a grid of cards. */
fun LazyGridScope.wide(content: @Composable LazyGridItemScope.() -> Unit) = item(span = { GridItemSpan(maxLineSpan) }, content = content)

/**
 * Whether a list [isScrolled] from an earlier time, which Android has kept, and [isLoading] what lay above that place.
 * It would begin at its top if it were shown without that.
 */
@Composable
fun isWaiting(isLoading: Boolean, isScrolled: () -> Boolean): Boolean {
    var isOver by remember { mutableStateOf(!isScrolled()) }
    if (!isLoading) isOver = true
    return !isOver
}

/** Follows the parts of a [list] around the items that are [seen], of which so many stand [above] its first row. */
@Composable
internal fun FollowSeen(list: LongList, above: Int = 0, seen: () -> List<Int>) = WhileSeen(list) {
    list.follow(
        snapshotFlow {
            val rows = seen().map { (it - above).coerceAtLeast(0) }
            (rows.minOrNull() ?: 0)..(rows.maxOrNull() ?: 0)
        },
    )
}
