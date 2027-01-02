package app.baander.books

import androidx.compose.foundation.focusGroup
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.News
import app.baander.design.ArtworkShape
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.ListRow
import app.baander.design.MenuItem
import app.baander.design.PassagePiece
import app.baander.design.PassageRow
import app.baander.design.Space
import app.baander.design.TextRole
import app.baander.library.Cover
import app.baander.library.LongRows
import app.baander.library.Nothing
import app.baander.library.Readable
import app.baander.library.Ways
import app.baander.reading.FoundCard
import app.baander.reading.FoundMessage
import app.baander.reading.MarksAsText
import app.baander.reading.isHighlight
import app.baander.reading.passage
import app.baander.reading.spoken
import app.baander.reading.swatch
import app.baander.start.outdented

private fun markMenu(marks: BookMarks, mark: Item) = listOf(
    MenuItem(mark.text("noteText")) { marks.write(mark) },
    MenuItem(mark.text("removeText"), isDestructive = true) { marks.remove(mark) },
)

/** The bookmarks and highlights of the open book, in its order. Those in sight are marked. */
@Composable
internal fun MarksOfBook(
    model: BookReaderModel, news: News, marks: BookMarks, list: LazyListState, onChoose: (place: Item?) -> Unit, first: FocusRequester, end: PaddingValues,
) {
    val bookmarks = model.bookmarks
    val language = model.book.language
    Following(bookmarks)
    Readable(bookmarks) {
        val message = bookmarks.value?.text("message").orEmpty()
        if (message.isNotEmpty()) return@Readable Nothing(message)
        MarksAsText(model, news)
        LazyColumn(Modifier.fillMaxSize().focusRequester(first).focusGroup(), list, end, verticalArrangement = Arrangement.spacedBy(2.dp)) {
            items(bookmarks.rows, { it.text("key") }) { mark ->
                val note = mark.text("note")
                PassageRow(
                    mark.title,
                    listOf(mark.passage.ifEmpty { note }).filter { it.isNotEmpty() }.map { PassagePiece(it, isMatch = false) },
                    { onChoose(mark.item("place")) },
                    isSelected = mark.isTrue("shown"),
                    lines = 2,
                    swatch = mark.swatch,
                    note = if (mark.isHighlight) note else "",
                    role = TextRole.BodySm,
                    language = if (mark.passage.isEmpty()) "" else language,
                    spoken = mark.spoken(language),
                    menu = { markMenu(marks, mark) },
                )
            }
        }
    }
}

/** A bookmark or a highlight among those in all books. */
@Composable
internal fun MarkInBook(mark: Item, ways: Ways) {
    val book = mark.text("bookName")
    val id = mark.text("bookId")
    val language = mark.text("language")
    ListRow(
        book,
        { ways.open(readerAt(id, mark.item("place"))) },
        subtitle = mark.title,
        swatch = mark.swatch,
        passage = mark.passage,
        note = mark.text("note"),
        menu = { markMenu(ways.personal.books.marks, mark) + listOfNotNull(ways.entry(R.string.menu_details, Page.Book(id))) },
        shape = ArtworkShape.FrontPage,
        language = language,
        spoken = mark.spoken(language),
    ) { Cover(mark.text("coverUrl"), book, whole = true) }
}

/** The books that have the [words] in their text, those with the most first, each with its best passages. */
@Composable
internal fun FoundBooks(found: LongList, words: String, ways: Ways) {
    val message = found.value?.text("message").orEmpty()
    // The rows of a list reach into the margin of the page, and these have a surface there.
    LongRows(found, {}, head = { Box(Modifier.padding(horizontal = Space.Sm, vertical = 8.dp)) { FoundMessage(message) } }) { _, row ->
        val book = row.item("book") ?: return@LongRows
        val finds = row.items("finds")
        Box(Modifier.padding(start = Space.Sm, end = Space.Sm, bottom = 14.dp)) {
            FoundCard {
                BookRow(book, ways)
                for (find in finds) FindRow(find, book.text("language"), { ways.open(readerAt(book.id, find.item("place"), words)) })
                val all = row.text("allText")
                if (all.isNotEmpty()) {
                    Button(all, { ways.open(readerAt(book.id, finds.firstOrNull()?.item("place"), words, listsFinds = true)) }, Modifier.outdented(12.dp), ButtonKind.Link)
                }
            }
        }
    }
}
