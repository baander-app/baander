package app.baander.reading

import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.PassageRow
import app.baander.design.Skeleton
import app.baander.design.Text
import app.baander.design.TextRole

/**
 * The search in the open issue: a field, and the pages that have the words. It lies beside the pages, or in a narrow
 * window over them, which [isOver] says. The entries of the shown pages are marked.
 */
@Composable
internal fun ReaderSearchList(
    search: ReaderSearch,
    list: LazyListState,
    isOver: Boolean,
    onFind: (String) -> Unit,
    onChoose: (Int) -> Unit,
    onClose: () -> Unit,
    modifier: Modifier = Modifier,
) {
    val colors = BaanderTheme.colors
    val title = stringResource(R.string.reader_search)
    val input = LocalInputModeManager.current
    val first = remember { FocusRequester() }
    // A finger that opens the list again wants to read what was found, and not the keyboard over it.
    LaunchedEffect(Unit) { if (input.inputMode == InputMode.Keyboard || search.searchable && search.words.isEmpty()) first.requestFocus() }
    val sides = WindowInsetsSides.Top + if (isOver) WindowInsetsSides.Horizontal else WindowInsetsSides.End
    Column(
        modifier
            .background(colors.card)
            .drawBehind { if (!isOver) drawRect(colors.border, size = Size(1.dp.toPx(), size.height)) }
            // A press beside an entry is not one on the page below.
            .pointerInput(Unit) { detectTapGestures {} }
            .semantics {
                paneTitle = title
                isTraversalGroup = true
            }
            .windowInsetsPadding(edges.only(sides)),
    ) {
        Row(Modifier.fillMaxWidth().heightIn(min = 52.dp).padding(start = 16.dp, end = 8.dp), Arrangement.spacedBy(4.dp), Alignment.CenterVertically) {
            Text(title, TextRole.Subtitle, Modifier.weight(1f), heading = true)
            IconButton(Lucide.X, stringResource(R.string.close), onClose, if (search.searchable) Modifier else Modifier.focusRequester(first))
        }
        if (search.searchable) {
            WordsField(rememberTextFieldState(search.words), onFind, Modifier.padding(start = 16.dp, end = 8.dp), Modifier.focusRequester(first))
        }
        // It goes on below Android's bar, which is not always there.
        val end = 16.dp + edges.asPaddingValues().calculateBottomPadding()
        LazyColumn(Modifier.weight(1f), list, PaddingValues(8.dp, 12.dp, 8.dp, end), verticalArrangement = Arrangement.spacedBy(2.dp)) {
            if (search.loading) {
                item("loading") {
                    val name = stringResource(R.string.words_searching)
                    Skeleton(Modifier.padding(horizontal = 8.dp).semantics { contentDescription = name })
                }
            }
            if (search.message.isNotEmpty()) {
                item("message") {
                    val spoken = Modifier.semantics { liveRegion = LiveRegionMode.Polite }
                    Text(search.message, TextRole.Body, spoken.padding(8.dp, 4.dp), if (search.failed) colors.destructive else colors.mutedForeground)
                }
            }
            if (search.failed) {
                item("again") { Button(stringResource(R.string.try_again), { onFind(search.words) }, Modifier.padding(horizontal = 8.dp)) }
            }
            items(search.pages) { page ->
                PassageRow(page.text("pageText"), page.pieces, { onChoose(page.pageNumber) }, isSelected = page.isTrue("shown"))
            }
        }
    }
}
