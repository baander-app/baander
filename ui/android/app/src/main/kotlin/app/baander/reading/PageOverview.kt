package app.baander.reading

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.lazy.grid.GridCells
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.foundation.lazy.grid.LazyVerticalGrid
import androidx.compose.foundation.lazy.grid.items
import androidx.compose.foundation.lazy.grid.rememberLazyGridState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.dp
import app.baander.core.WhileSeen
import app.baander.design.PageTile
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map

/** Two columns stand beside the pages, and more where the panel covers a window that is wider. */
private val LeastTileWidth = 128.dp

/**
 * Small pictures of all pages. It opens with the shown page in the middle, which gets the [first] focus, and follows a turn
 * that leaves its view, unless the member has scrolled it since. The lines run as the issue is read.
 */
@Composable
internal fun PageOverview(model: ReaderModel, onChoose: (Int) -> Unit, first: FocusRequester, end: PaddingValues) {
    WhileSeen(model, model::followOverview)
    val pages = model.overview.pages
    val current = pages.indexOfFirst { it.page == model.overview.current }
    if (current < 0) return
    val state = rememberLazyGridState(current)
    val following = remember(state) { Following(state) }
    LaunchedEffect(following, current) { following.show(current) }
    LaunchedEffect(model, state) {
        snapshotFlow { state.layoutInfo.visibleItemsInfo.let { seen -> seen.firstOrNull()?.let { it.index to seen.last().index } } }
            .filterNotNull()
            .map { (from, to) -> model.overview.pages.getOrNull(from)?.page to model.overview.pages.getOrNull(to)?.page }
            .distinctUntilChanged()
            .collect { (from, to) -> if (from != null && to != null) model.seeOverview(from, to) }
    }
    CompositionLocalProvider(LocalLayoutDirection provides if (model.overview.rightToLeft) LayoutDirection.Rtl else LayoutDirection.Ltr) {
        LazyVerticalGrid(
            GridCells.Adaptive(LeastTileWidth),
            Modifier.fillMaxSize(),
            state,
            end,
            verticalArrangement = Arrangement.spacedBy(4.dp),
            horizontalArrangement = Arrangement.spacedBy(4.dp),
        ) {
            items(pages, { it.page }) { page ->
                val choose = {
                    following.stay()
                    onChoose(page.page)
                }
                val place = if (page.page == model.overview.current) Modifier.focusRequester(first) else Modifier
                PageTile(page.number, page.label, page.aspect, choose, place, page.shown, page.bookmarked) { SmallPicture(model, page) }
            }
        }
    }
}

/** Keeps the shown page in sight for as long as the grid stands where this has put it. */
private class Following(private val state: LazyGridState) {
    private var put: Pair<Int, Int>? = null
    private val place get() = state.firstVisibleItemIndex to state.firstVisibleItemScrollOffset

    /** The member is content with this place. */
    fun stay() {
        put = place
    }

    suspend fun show(index: Int) {
        snapshotFlow { state.layoutInfo.visibleItemsInfo.isNotEmpty() }.first { it }
        val isFirst = put == null
        if (!isFirst && (put != place || isInSight(index))) return
        state.scrollToItem(index)
        val height = state.layoutInfo.visibleItemsInfo.firstOrNull { it.index == index }?.size?.height ?: 0
        state.scrollToItem(index, -(state.layoutInfo.run { viewportEndOffset - viewportStartOffset } - height) / 2)
        stay()
    }

    private fun isInSight(index: Int): Boolean {
        val view = state.layoutInfo
        val item = view.visibleItemsInfo.firstOrNull { it.index == index } ?: return false
        return item.offset.y >= view.viewportStartOffset && item.offset.y + item.size.height <= view.viewportEndOffset
    }
}

@Composable
private fun BoxScope.SmallPicture(model: ReaderModel, page: Overview.Page) {
    var size by remember { mutableStateOf(IntSize.Zero) }
    val picture = pictureOf(model, page.page, page.picture, size)
    val paper = Paper.of(model.reader.paper)
    Box(Modifier.matchParentSize().onSizeChanged { size = it }.drawBehind { drawPage(picture, paper) })
}
