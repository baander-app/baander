package app.baander.reading

import androidx.annotation.StringRes
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.runtime.withFrameNanos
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
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.BesidePage
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.Tabs

/**
 * The parts of a panel. An issue has [Pages] and a book has [Contents], and a comic has no [Search]. The client core keeps
 * by its [key] which of the others was open last.
 */
internal enum class PanelTab(@param:StringRes val title: Int, val key: String?) {
    Pages(R.string.reader_pages, "pages"),
    Contents(R.string.book_contents, "contents"),
    Bookmarks(R.string.section_bookmarks, "bookmarks"),
    Search(R.string.kind_search, null),
    ;

    companion object {
        val OfBook = listOf(Contents, Bookmarks, Search)
        fun of(reader: Reader) = listOfNotNull(Pages, Bookmarks, Search.takeIf { reader.offersSearch })
    }
}

/** The one that was open last, by its [key], or the first. */
internal fun List<PanelTab>.lastShown(key: String) = firstOrNull { it.key == key } ?: first()

/** The frames in which the content of a tab comes. */
private const val PATIENCE = 10

/**
 * One [tab] of the [tabs] beside the pages of an open reader, or in a narrow window over them, which [isOver] says. While it
 * [takesFocus], what its [content] gives the requester to gets the focus, or otherwise the button that closes the panel. A
 * finger has no use for that, unless somebody [wants to type][isTyped].
 */
@Composable
internal fun ReaderPanel(
    tabs: List<PanelTab>,
    tab: PanelTab,
    onTab: (PanelTab) -> Unit,
    isOver: Boolean,
    takesFocus: Boolean,
    isTyped: Boolean,
    onFocused: () -> Unit,
    onClose: () -> Unit,
    modifier: Modifier = Modifier,
    content: @Composable ColumnScope.(first: FocusRequester) -> Unit,
) = BesidePage {
    val colors = BaanderTheme.colors
    val title = stringResource(tab.title)
    val input = LocalInputModeManager.current
    val first = remember(tab) { FocusRequester() }
    val close = remember { FocusRequester() }
    LaunchedEffect(tab, takesFocus) {
        if (!takesFocus) return@LaunchedEffect
        if (input.inputMode == InputMode.Keyboard || isTyped) {
            for (frame in 1..PATIENCE) {
                withFrameNanos {}
                if (first.requestFocus()) break
                if (frame == PATIENCE) close.requestFocus()
            }
        }
        onFocused()
    }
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
        Row(Modifier.fillMaxWidth().heightIn(min = 52.dp).padding(end = 8.dp), verticalAlignment = Alignment.CenterVertically) {
            Tabs(tabs.map { stringResource(it.title) }, tabs.indexOf(tab), { onTab(tabs[it]) }, Modifier.weight(1f))
            IconButton(Lucide.X, stringResource(R.string.close), onClose, Modifier.focusRequester(close))
        }
        content(first)
    }
}
