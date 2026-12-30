package app.baander.reading

import androidx.compose.foundation.focusGroup
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.Shown
import app.baander.design.ArtworkShape
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Field
import app.baander.design.ListRow
import app.baander.design.MenuItem
import app.baander.design.PassagePiece
import app.baander.design.PassageRow
import app.baander.design.Sheet
import app.baander.design.Space
import app.baander.design.TextRole
import app.baander.library.Cover
import app.baander.library.LongRows
import app.baander.library.Nothing
import app.baander.library.Readable
import app.baander.library.Ways
import app.baander.listening.BrowseHead
import app.baander.listening.Browsing
import app.baander.listening.acrossPage
import kotlinx.coroutines.launch

@Composable
private fun markMenu(marks: Marks, mark: Item): List<MenuItem> {
    val issue = mark.text("issueId")
    val note = mark.text("note")
    val id = mark.text("markId")
    val noteLabel = stringResource(if (note.isEmpty()) R.string.note_add else R.string.note_edit)
    if (mark.isHighlight) {
        return listOf(
            MenuItem(noteLabel) { marks.write(issue, mark.pageNumber, id, note) },
            MenuItem(stringResource(R.string.highlight_remove), isDestructive = true) { marks.removeHighlight(issue, id) },
        )
    }
    return listOf(
        MenuItem(noteLabel) { marks.write(issue, mark.pageNumber, note) },
        MenuItem(stringResource(R.string.bookmark_remove), isDestructive = true) { marks.remove(issue, mark.pageNumber, note) },
    )
}

private val Item.isHighlight get() = text("kind") == "highlight"

/** The page that a mark opens. A shorter file can have left it behind the last one. */
private val Item.pageToOpen get() = number("openPage").toInt()

private val Item.swatch get() = if (isHighlight) swatchOf(text("color")) else null

/** What a mark is called for a screen reader. */
private fun Modifier.named(mark: Item) = mark.text("label").let { label -> if (label.isEmpty()) this else semantics { contentDescription = label } }

/** The [bookmarks] and highlights of the open issue, by page. Those of the shown pages are marked. */
@Composable
internal fun IssueBookmarks(bookmarks: Shown, marks: Marks, list: LazyListState, onChoose: (Int) -> Unit, first: FocusRequester, end: PaddingValues) {
    Following(bookmarks)
    Readable(bookmarks) {
        val message = bookmarks.value?.text("message").orEmpty()
        if (message.isNotEmpty()) return@Readable Nothing(message)
        LazyColumn(Modifier.fillMaxSize().focusRequester(first).focusGroup(), list, end, verticalArrangement = Arrangement.spacedBy(2.dp)) {
            items(bookmarks.rows, { it.text("key") }) { mark ->
                val text = mark.text("text")
                PassageRow(
                    mark.title,
                    if (text.isEmpty()) emptyList() else listOf(PassagePiece(text, isMatch = false)),
                    { onChoose(mark.pageToOpen) },
                    Modifier.named(mark),
                    isSelected = mark.isTrue("shown"),
                    lines = 2,
                    swatch = mark.swatch,
                    note = if (mark.isHighlight) mark.text("note") else "",
                    menu = { markMenu(marks, mark) },
                )
            }
        }
    }
}

/** The bookmarks and highlights in all issues, the newest first. The field looks for words in their passages and notes. */
@Composable
fun BookmarksSection(ways: Ways) {
    val bookmarks = ways.personal.reading.bookmarks
    val list = bookmarks.list
    Browsing(bookmarks)
    LongRows(list, {}, head = {
        val isEmpty = list.total == 0
        // Nobody needs a field for a list that has nothing.
        if (!isEmpty || bookmarks.words.isNotEmpty() || bookmarks.field.text.isNotEmpty()) {
            Box(Modifier.padding(start = Space.Sm, end = Space.Sm, bottom = 8.dp)) { BrowseHead(bookmarks, stringResource(R.string.bookmarks_hint)) }
        }
        if (isEmpty) Box(Modifier.acrossPage()) { Nothing(list.value?.text("message").orEmpty()) }
    }) { _, mark ->
        val issue = mark.text("issueName")
        ListRow(
            issue,
            { ways.open(Page.Reader(mark.text("issueId"), mark.pageToOpen)) },
            Modifier.named(mark),
            subtitle = mark.title,
            swatch = mark.swatch,
            passage = if (mark.isHighlight) mark.text("text") else "",
            note = mark.text("note"),
            menu = { markMenu(ways.personal.reading.marks, mark) + listOfNotNull(ways.entry(R.string.menu_details, Page.Issue(mark.text("issueId")))) },
            shape = ArtworkShape.FrontPage,
            // The date of the issue stands at the end of its name.
            wraps = true,
        ) { Cover(mark.text("coverUrl"), issue, whole = true) }
    }
}

/** The note that the member is writing. What they have typed stays until the server has it. */
@Composable
fun NoteSheet(marks: Marks) {
    val writing = marks.writing ?: return
    key(writing) {
        val note = rememberTextFieldState(writing.note)
        val scope = rememberCoroutineScope()
        val focus = remember { FocusRequester() }
        var problem by remember { mutableStateOf<String?>(null) }
        var isSending by remember { mutableStateOf(false) }
        val save = {
            isSending = true
            scope.launch {
                try {
                    marks.save(writing, note.text.toString())
                } catch (failure: ClientFailure) {
                    problem = failure.message
                }
                isSending = false
            }
            Unit
        }
        Sheet(stringResource(R.string.note_page, writing.page), marks::stopWriting) {
            Column(Modifier.padding(horizontal = 12.dp)) {
                Field(
                    note,
                    stringResource(R.string.note),
                    Modifier.focusRequester(focus),
                    showLabel = false,
                    placeholder = stringResource(R.string.note),
                    error = problem,
                    keyboardOptions = KeyboardOptions(KeyboardCapitalization.Sentences),
                    lines = 4,
                )
                Row(Modifier.fillMaxWidth().padding(top = 16.dp), Arrangement.spacedBy(8.dp)) {
                    Button(stringResource(R.string.cancel), marks::stopWriting, Modifier.weight(1f), role = TextRole.Body)
                    Button(stringResource(R.string.note_save), save, Modifier.weight(1f), ButtonKind.Primary, enabled = !isSending, role = TextRole.Body)
                }
            }
            LaunchedEffect(Unit) { focus.requestFocus() }
        }
    }
}
