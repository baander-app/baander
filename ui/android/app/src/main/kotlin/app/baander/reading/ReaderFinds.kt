package app.baander.reading

import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.PassageRow
import app.baander.design.Text
import app.baander.design.TextRole
import kotlinx.coroutines.flow.drop

/** Leads through what a search has found, without its list: to the find before, to the next one, and back to pages without marks. */
@Composable
internal fun FindStrip(strip: Reader.FindStrip, model: PagesModel, modifier: Modifier = Modifier) = Row(
    modifier.semantics { isTraversalGroup = true }, verticalAlignment = Alignment.CenterVertically,
) {
    val before = remember { FocusRequester() }
    val after = remember { FocusRequester() }
    var focused by remember { mutableStateOf<FocusRequester?>(null) }
    fun Modifier.keepsFocus(own: FocusRequester) = focusRequester(own).onFocusChanged { if (it.isFocused) focused = own }
    // A button that is off loses the focus, and the keys would be lost with it.
    LaunchedEffect(strip.hasPrevious, strip.hasNext) {
        if (focused == after && !strip.hasNext && strip.hasPrevious) before.requestFocus()
        if (focused == before && !strip.hasPrevious && strip.hasNext) after.requestFocus()
    }
    IconButton(Lucide.ChevronUp, stringResource(R.string.find_previous), { model.stepFind(-1) }, Modifier.keepsFocus(before), enabled = strip.hasPrevious)
    Text(strip.text, TextRole.BodySm, Modifier.widthIn(min = 72.dp).semantics { liveRegion = LiveRegionMode.Polite }, align = TextAlign.Center)
    IconButton(Lucide.ChevronDown, stringResource(R.string.find_next), { model.stepFind(1) }, Modifier.keepsFocus(after), enabled = strip.hasNext)
    IconButton(Lucide.X, stringResource(R.string.find_end), { model.find("") }, Modifier.onFocusChanged { if (it.isFocused) focused = null })
}

/**
 * The field of the search in what is open, which shows its [words] also when that began or ended elsewhere. What somebody sends
 * is for [onSend]. Once they have emptied the field, [onEnd] takes the marks from the pages.
 */
@Composable
internal fun SearchField(words: String, onSend: (String) -> Unit, onEnd: () -> Unit, first: FocusRequester) {
    val field = rememberTextFieldState(words)
    LaunchedEffect(words) { if (field.text.toString().trim() != words) field.setTextAndPlaceCursorAtEnd(words) }
    WhenEmptied(field, onEnd)
    WordsField(field, onSend, Modifier.padding(start = 16.dp, top = 4.dp, end = 8.dp), Modifier.focusRequester(first))
}

@Composable
private fun WhenEmptied(field: TextFieldState, onEmptied: () -> Unit) = LaunchedEffect(field) {
    snapshotFlow { field.text.isEmpty() }.drop(1).collect { if (it) onEmptied() }
}

/** What somebody searched for before, in place of the finds while there are no words. */
internal fun LazyListScope.lastSearches(searches: LastSearches, onSearch: (String) -> Unit) {
    val before = searches.before
    if (before.words.isEmpty()) return
    item("title") {
        Text(before.title, TextRole.BodySm, Modifier.fillMaxWidth().padding(8.dp, 12.dp, 8.dp, 4.dp), BaanderTheme.colors.mutedForeground, weight = 600, heading = true)
    }
    items(before.words, { "before $it" }) { words -> PassageRow(words, emptyList(), { onSearch(words) }, role = TextRole.Body) }
    item("forget") { Button(before.forgetText, searches::forget, Modifier.padding(top = 4.dp), ButtonKind.Link) }
}
