package app.baander.reading

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.PassageRow
import app.baander.design.Skeleton
import app.baander.design.Text
import app.baander.design.TextRole

/**
 * The search in the open issue: a field, and the pages that have the words, or without words what was searched before. The
 * entries of the shown pages are marked.
 */
@Composable
internal fun ReaderSearchList(
    model: ReaderModel,
    list: LazyListState,
    onFind: (String) -> Unit,
    onChoose: (Int) -> Unit,
    first: FocusRequester,
    end: PaddingValues,
) {
    val colors = BaanderTheme.colors
    val search = model.search
    if (search.searchable) SearchField(search.words, onFind, { model.find("") }, first)
    LaunchedEffect(model) { model.searches.follow() }
    LazyColumn(Modifier.fillMaxSize(), list, end, verticalArrangement = Arrangement.spacedBy(2.dp)) {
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
        if (search.searchable && search.words.isEmpty()) lastSearches(model.searches, onFind)
        items(search.pages) { page ->
            PassageRow(page.text("pageText"), page.pieces, { onChoose(page.pageNumber) }, isSelected = page.isTrue("shown"), language = model.reader.language)
        }
    }
}
