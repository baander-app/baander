package app.baander.listening

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.Shown
import app.baander.design.ArtworkShape
import app.baander.design.BackBar
import app.baander.design.Card
import app.baander.design.CardLine
import app.baander.design.ListRow
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.shelfWidth
import app.baander.library.LongCards
import app.baander.library.LongRows
import app.baander.library.Nothing
import app.baander.library.Quiet
import app.baander.library.Section
import app.baander.library.StartPage
import app.baander.library.Ways
import app.baander.library.dotted
import app.baander.library.rowPadding
import app.baander.library.shelf

@Composable
fun AudiobooksHome(ways: Ways, onSection: (Section) -> Unit) {
    val listening = ways.personal.listening
    val width = Modifier.width(ArtworkShape.Book.shelfWidth)
    val readings = listOf(listening.begunBooks, listening.newestBooks, listening.someSeries, listening.someAuthors)
    StartPage(readings, stringResource(R.string.audiobooks_empty)) {
        shelf({ stringResource(R.string.shelf_continue_listening) }, "begun", listening.begunBooks.rows) { BegunCard(it, ways, width) }
        val onNewest = {
            listening.books.showAllBy(Order.Newest)
            onSection(Section.AllAudiobooks)
        }
        shelf({ stringResource(R.string.shelf_recently_added) }, "newest", listening.newestBooks.rows, onNewest) { BookCard(it, ways, width) }
        shelf({ stringResource(R.string.section_series) }, "series", listening.someSeries.rows, { onSection(Section.BookSeries) }) { SeriesCard(it, ways, width) }
        shelf({ stringResource(R.string.section_authors) }, "authors", listening.someAuthors.rows, { onSection(Section.Authors) }) { AuthorCard(it, ways, width) }
    }
}

@Composable
private fun BookCard(book: Item, ways: Ways, modifier: Modifier = Modifier) = SpokenCard(book, book.text("authorsText"), ways, modifier)

@Composable
private fun GroupCard(group: Item, page: Page, ways: Ways, modifier: Modifier) {
    val lines = listOf(group.text("authorsText"), group.text("booksText")).filter { it.isNotEmpty() }.map { CardLine(it) }
    Card(group.title, { ways.open(page) }, modifier, shape = ArtworkShape.Book, lines = lines) { CoverOf(group) }
}

@Composable
private fun AuthorCard(author: Item, ways: Ways, modifier: Modifier) = GroupCard(author, Page.Author(author.title), ways, modifier)

@Composable
private fun SeriesCard(series: Item, ways: Ways, modifier: Modifier) = GroupCard(series, Page.BookSeries(series.title), ways, modifier)

@Composable
private fun GroupRow(group: Item, page: Page, ways: Ways) =
    ListRow(group.title, { ways.open(page) }, subtitle = dotted(group.text("authorsText"), group.text("booksText")), shape = ArtworkShape.Book) { CoverOf(group) }

@Composable
fun AuthorRow(author: Item, ways: Ways) = GroupRow(author, Page.Author(author.title), ways)

@Composable
fun BookSeriesRow(series: Item, ways: Ways) = GroupRow(series, Page.BookSeries(series.title), ways)

/** A book that was found by its name. */
@Composable
fun BookRow(book: Item, ways: Ways) = ListRow(
    book.title,
    { ways.open(Page.Audiobook(book.id)) },
    subtitle = book.text("authorsText"),
    menu = { spokenMenu(ways, book) },
    shape = ArtworkShape.Book,
) { CoverOf(book) }

@Composable
fun AllAudiobooks(ways: Ways) {
    val books = ways.personal.listening.books
    Browsing(books)
    val nothing = stringResource(if (books.words.isEmpty()) R.string.audiobooks_empty else R.string.audiobooks_not_found)
    LongCards(books.list, ArtworkShape.Book, { Nothing(nothing) }, head = { BrowseHead(books, stringResource(R.string.audiobooks_hint)) }) { BookCard(it, ways) }
}

@Composable
fun AuthorsSection(ways: Ways) =
    Groups(ways.personal.listening.authors, R.string.authors_hint, R.string.authors_empty, R.string.authors_not_found) { AuthorRow(it, ways) }

@Composable
fun BookSeriesSection(ways: Ways) =
    Groups(ways.personal.listening.series, R.string.series_hint, R.string.series_empty, R.string.series_not_found) { BookSeriesRow(it, ways) }

@Composable
private fun Groups(groups: Browsed, hint: Int, empty: Int, notFound: Int, row: @Composable (Item) -> Unit) {
    Browsing(groups)
    val nothing = stringResource(if (groups.words.isEmpty()) empty else notFound)
    LongRows(groups.list, { Nothing(nothing) }, head = {
        Box(Modifier.padding(start = Space.Sm, end = Space.Sm, bottom = 8.dp)) { BrowseHead(groups, stringResource(hint)) }
        if (groups.list.total == 0) Box(Modifier.acrossPage()) { Nothing(nothing) }
    }) { _, group -> row(group) }
}

/** The books of an author, under their series, or those of a series in its order. */
@Composable
fun BooksPage(books: LongList, name: String, isSeries: Boolean, ways: Ways, onBack: () -> Unit) = Column(Modifier.fillMaxSize()) {
    BackBar(null, onBack)
    LongCards(books, ArtworkShape.Book, { Nothing(stringResource(R.string.books_none)) }, head = {
        Column(Modifier.padding(top = 8.dp)) {
            Text(name, TextRole.TitleLg, heading = true)
            val authors = books[0]?.takeIf { isSeries }?.text("authorsText").orEmpty()
            Quiet(dotted(authors, books.total?.takeIf { it > 0 }?.let { pluralStringResource(R.plurals.books, it, it) }.orEmpty()))
        }
    }) { SpokenCard(it, it.text(if (isSeries) "placeText" else "seriesText"), ways) }
}

/** A book: its head stays above the chapters, of which the one is in sight that the member stopped in. */
@Composable
fun AudiobookPage(shown: Shown, ways: Ways, onBack: () -> Unit) = SpokenPage(shown, onBack) { book ->
    var isOpen by rememberSaveable { mutableStateOf(false) }
    val current = chapterOf(book, ways)
    HeadedPage(onBack, { back ->
        SpokenHead(book.title, { CoverOf(book) }, back, { isOpen = true }, { PlayOrPause(book, ways, it) }) {
            Authors(book, ways)
            Progress(book)
        }
    }) { first ->
        LazyColumn(Modifier.fillMaxSize(), rememberLazyListState(if (first == null) firstShown(current) else 0), rowPadding) {
            if (first != null) item("head") { Box(Modifier.acrossPage()) { first() } }
            if (book.items("chapters").isEmpty()) item("nothing") { Box(Modifier.acrossPage()) { Nothing(stringResource(R.string.audiobook_no_chapters)) } }
            chapters(book, current, ways)
        }
    }
    if (isOpen) BookDetails(book, ways) { isOpen = false }
}

/** One author is the way to their books. */
@Composable
private fun Authors(book: Item, ways: Ways) {
    val only = book.texts("authors").singleOrNull() ?: return Quiet(book.text("authorsText"))
    HeadLink(only) { ways.open(Page.Author(only)) }
}

@Composable
private fun BookDetails(book: Item, ways: Ways, onClose: () -> Unit) {
    val open = { page: Page ->
        onClose()
        ways.open(page)
    }
    SpokenDetails(book.title, { CoverOf(book) }, onClose, {
        Quiet(book.text("subtitle"))
        val narrators = book.text("narratorsText")
        if (narrators.isNotEmpty()) Quiet(stringResource(R.string.read_by, narrators))
        Quiet(book.text("factsText"))
        if (book.isTrue("isFinished")) Progress(book)
    }) {
        for (author in book.texts("authors")) NameRow(author, stringResource(R.string.author)) { open(Page.Author(author)) }
        val series = book.text("series")
        if (series.isNotEmpty()) {
            NameRow(series, dotted(stringResource(R.string.book_series), book.text("placeText"))) { open(Page.BookSeries(series)) }
        }
        MarksAndDevices(book, ways, onClose)
        val description = book.text("description")
        if (description.isNotEmpty()) Text(description, TextRole.Body, Modifier.padding(horizontal = 12.dp, vertical = 8.dp))
    }
}
