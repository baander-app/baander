package app.baander.reading

import android.content.ActivityNotFoundException
import android.content.Intent
import androidx.compose.foundation.focusGroup
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.books.MarkInBook
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.News
import app.baander.design.ArtworkShape
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.ListRow
import app.baander.design.MenuItem
import app.baander.design.PassagePiece
import app.baander.design.PassageRow
import app.baander.design.SmallPage
import app.baander.design.Space
import app.baander.design.inLanguage
import app.baander.library.Cover
import app.baander.library.LongRows
import app.baander.library.Nothing
import app.baander.library.Readable
import app.baander.library.Ways
import app.baander.listening.BrowseHead
import app.baander.listening.Browsed
import app.baander.listening.Browsing
import app.baander.listening.acrossPage
import app.baander.start.outdented
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.launch

@Composable
private fun markMenu(marks: Marks, mark: Item): List<MenuItem> {
    val issue = mark.text("issueId")
    val note = mark.text("note")
    val id = mark.text("markId")
    val noteLabel = stringResource(if (note.isEmpty()) R.string.note_add else R.string.note_edit)
    if (mark.isHighlight) {
        return listOf(
            MenuItem(noteLabel) { marks.write(issue, mark.pageNumber, id, note, mark.text("text")) },
            MenuItem(stringResource(R.string.highlight_remove), isDestructive = true) { marks.removeHighlight(issue, id) },
        )
    }
    return listOf(
        MenuItem(noteLabel) { marks.write(issue, mark.pageNumber, note) },
        MenuItem(stringResource(R.string.bookmark_remove), isDestructive = true) { marks.remove(issue, mark.pageNumber, note) },
    )
}

internal val Item.isHighlight get() = text("kind") == "highlight"

/** The page that a mark opens. A shorter file can have left it behind the last one. */
private val Item.pageToOpen get() = number("openPage").toInt()

/** That of a highlight, which has a place on its page. */
private val Item.shownId get() = text("markId").takeIf { isHighlight && it.isNotEmpty() }

internal val Item.swatch get() = if (isHighlight) swatchOf(text("color")) else null

/** What a mark shows of its page: the highlighted passage, or the first words at a bookmark of a book that has no note. */
internal val Item.passage get() = text(if (isHighlight) "text" else "words")

/** What a mark is called for a screen reader, with the words of its page in the voice of their [language]. */
internal fun Item.spoken(language: String) = inLanguage(text("label"), language, passage)

/** Above the marks of what is open: all of them as one text, for the clipboard or for another app. */
@Composable
internal fun MarksAsText(model: PagesModel, news: News) {
    val scope = rememberCoroutineScope()
    val context = LocalContext.current
    val noApp = stringResource(R.string.marks_no_app)
    val share = {
        scope.launch {
            val text = model.marksText()?.text("text") ?: return@launch
            val sending = Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, text)
            try {
                context.startActivity(Intent.createChooser(sending, null))
            } catch (_: ActivityNotFoundException) {
                news.tell(noApp, isError = true)
            }
        }
        Unit
    }
    Row(Modifier.fillMaxWidth().padding(end = 8.dp), Arrangement.End) {
        Button(stringResource(R.string.marks_copy), rememberCopying(news, model::marksText), kind = ButtonKind.Link)
        Button(stringResource(R.string.marks_share), share, kind = ButtonKind.Link)
    }
}

/** The [bookmarks] and highlights of the open issue, by page. Those of the shown pages are marked. */
@Composable
internal fun IssueBookmarks(
    model: ReaderModel, news: News, marks: Marks, list: LazyListState, onChoose: (page: Int, mark: String?) -> Unit, first: FocusRequester, end: PaddingValues,
) {
    val bookmarks = model.bookmarks
    val language = model.reader.language
    Following(bookmarks)
    LaunchedEffect(model, list) {
        try {
            snapshotFlow { list.layoutInfo.visibleItemsInfo.let { seen -> if (seen.isEmpty()) null else seen.first().index..seen.last().index } }
                .distinctUntilChanged()
                .collect(model::seeMarks)
        } finally {
            model.seeMarks(null)
        }
    }
    Readable(bookmarks) {
        val message = bookmarks.value?.text("message").orEmpty()
        if (message.isNotEmpty()) return@Readable Nothing(message)
        MarksAsText(model, news)
        LazyColumn(Modifier.fillMaxSize().focusRequester(first).focusGroup(), list, end, verticalArrangement = Arrangement.spacedBy(2.dp)) {
            items(bookmarks.rows, { it.text("key") }) { mark ->
                val text = mark.text("text")
                PassageRow(
                    mark.title,
                    if (text.isEmpty()) emptyList() else listOf(PassagePiece(text, isMatch = false)),
                    { onChoose(mark.pageToOpen, mark.shownId) },
                    isSelected = mark.isTrue("shown"),
                    lines = 2,
                    swatch = mark.swatch,
                    note = if (mark.isHighlight) mark.text("note") else "",
                    beside = if (mark.isTrue("showsPage")) ({ PageOfMark(model, mark) }) else null,
                    language = if (mark.isHighlight) language else "",
                    spoken = mark.spoken(language),
                    menu = { markMenu(marks, mark) },
                )
            }
        }
    }
}

/** The page of a bookmark without a note, which nothing else tells from the others. */
@Composable
private fun PageOfMark(model: ReaderModel, mark: Item) =
    SmallPage(mark.number("aspect").toFloat(), Modifier.width(32.dp)) { SmallPicture(model, mark.pageToOpen, mark.number("picture").toInt()) }

/** The bookmarks and highlights in all issues, or those in all books, the newest first. The field looks for words in their passages and notes. */
@Composable
fun BookmarksSection(ways: Ways) {
    val library = ways.personal.library
    var showsBooks by rememberSaveable { mutableStateOf(false) }
    val inBooks = library.hasBooks && (showsBooks || !library.hasIssues)
    val choice = @Composable {
        if (library.hasIssues && library.hasBooks) IssuesOrBooks(inBooks, { showsBooks = it }, Modifier.outdented(Space.Sm))
    }
    // What Android keeps of each stands under this name, which has to be the same after a new start.
    key(inBooks) {
        if (inBooks) AllMarks(ways.personal.books.bookmarks, choice) { MarkInBook(it, ways) } else AllMarks(ways.personal.reading.bookmarks, choice) { MarkInIssue(it, ways) }
    }
}

@Composable
private fun AllMarks(bookmarks: Browsed, choice: @Composable () -> Unit, row: @Composable (Item) -> Unit) {
    // It puts the words back that Android has kept, and with them another list in place of the first.
    Browsing(bookmarks)
    val list = bookmarks.list
    LongRows(list, {}, head = {
        val isEmpty = list.total == 0
        // Nobody needs a field for a list that has nothing.
        if (!isEmpty || bookmarks.words.isNotEmpty() || bookmarks.field.text.isNotEmpty()) {
            Box(Modifier.padding(start = Space.Sm, end = Space.Sm, bottom = 8.dp)) { BrowseHead(bookmarks, stringResource(R.string.bookmarks_hint)) }
        }
        choice()
        if (isEmpty) Box(Modifier.acrossPage()) { Nothing(list.value?.text("message").orEmpty()) }
    }) { _, mark -> row(mark) }
}

@Composable
private fun MarkInIssue(mark: Item, ways: Ways) {
    val issue = mark.text("issueName")
    val language = mark.text("language")
    ListRow(
        issue,
        { ways.open(Page.Reader(mark.text("issueId"), mark.pageToOpen, mark = mark.shownId.orEmpty())) },
        subtitle = mark.title,
        swatch = mark.swatch,
        passage = mark.passage,
        note = mark.text("note"),
        menu = { markMenu(ways.personal.reading.marks, mark) + listOfNotNull(ways.entry(R.string.menu_details, Page.Issue(mark.text("issueId")))) },
        shape = ArtworkShape.FrontPage,
        // The date of the issue stands at the end of its name.
        wraps = true,
        language = language,
        spoken = mark.spoken(language),
    ) { Cover(mark.text("pictureUrl"), issue, whole = true) }
}
