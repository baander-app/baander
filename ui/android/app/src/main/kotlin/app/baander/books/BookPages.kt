package app.baander.books

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.Shown
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.SectionTitle
import app.baander.design.Shelf
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.ToggleButton
import app.baander.design.shelfWidth
import app.baander.library.Actions
import app.baander.library.LongCards
import app.baander.library.LongRows
import app.baander.library.Nothing
import app.baander.library.Quiet
import app.baander.library.Ways
import app.baander.library.dotted
import app.baander.library.rowPadding
import app.baander.listening.BrowseHead
import app.baander.listening.Browsed
import app.baander.listening.Browsing
import app.baander.listening.HeadLink
import app.baander.listening.HeadedPage
import app.baander.listening.NameRow
import app.baander.listening.SpokenDetails
import app.baander.listening.SpokenHead
import app.baander.listening.SpokenPage
import app.baander.listening.acrossPage
import app.baander.listening.firstShown
import app.baander.start.outdented

/** What the member is reading, the authors and the series, and below them all books. Whoever looks for some of them sees those alone. */
@Composable
fun BooksSection(ways: Ways) {
    val books = ways.personal.books
    val all = books.all
    val shelves = listOf(books.begun, books.someAuthors, books.someSeries)
    Following(*shelves.toTypedArray())
    Browsing(all)
    // They stand above the list, which would lose its place if they came later.
    if (shelves.any { it.reading.loading }) return Skeleton(Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp))
    LongCards(all.list, ArtworkShape.FrontPage, { Nothing(all.list.value?.text("message").orEmpty()) }, head = {
        Column {
            if (all.words.isEmpty() && !all.isNarrowed) Shelves(books, ways)
            SectionTitle(stringResource(R.string.section_all_titles))
            BrowseHead(all, stringResource(R.string.books_hint), icons = false) {
                ToggleButton(stringResource(R.string.section_favorites), all.isNarrowed, { all.narrow(!all.isNarrowed) })
            }
        }
    }) { BookCard(it, ways) }
}

@Composable
private fun Shelves(books: BooksModel, ways: Ways) {
    val width = Modifier.width(ArtworkShape.FrontPage.shelfWidth)
    Column(Modifier.outdented(BaanderTheme.pageMargin)) {
        BookShelf(R.string.shelf_continue_reading, books.begun) { BegunBookCard(it, ways, width) }
        BookShelf(R.string.section_authors, books.someAuthors, { ways.open(Page.BookAuthors) }) { AuthorCard(it, ways, width) }
        BookShelf(R.string.section_series, books.someSeries, { ways.open(Page.AllSeriesOfBooks) }) { SeriesCard(it, ways, width) }
    }
}

/** One that has nothing leaves no gap. */
@Composable
private fun BookShelf(title: Int, shown: Shown, onOpen: (() -> Unit)? = null, card: @Composable (Item) -> Unit) {
    if (shown.rows.isEmpty()) return
    Shelf(stringResource(title), Modifier.padding(bottom = Space.Md), onOpen) { items(shown.rows) { card(it) } }
}

@Composable
fun BookAuthorsPage(ways: Ways, onBack: () -> Unit) =
    GroupsPage(R.string.section_authors, R.string.authors_hint, ways.personal.books.authors, onBack) { AuthorRow(it, ways) }

@Composable
fun BookSeriesPage(ways: Ways, onBack: () -> Unit) =
    GroupsPage(R.string.section_series, R.string.series_hint, ways.personal.books.series, onBack) { SeriesRow(it, ways) }

/** All authors or all series, by name. */
@Composable
private fun GroupsPage(title: Int, hint: Int, groups: Browsed, onBack: () -> Unit, row: @Composable (Item) -> Unit) = Column(Modifier.fillMaxSize()) {
    BackBar(stringResource(title), onBack)
    Browsing(groups)
    LongRows(groups.list, {}, head = {
        Box(Modifier.padding(start = Space.Sm, end = Space.Sm, bottom = 8.dp)) { BrowseHead(groups, stringResource(hint), icons = false) }
        if (groups.list.total == 0) Box(Modifier.acrossPage()) { Nothing(groups.list.value?.text("message").orEmpty()) }
    }) { _, group -> row(group) }
}

/** The books of an author by title, or those of a series in its order. */
@Composable
fun BooksOfPage(books: LongList, name: String, isSeries: Boolean, ways: Ways, onBack: () -> Unit) = Column(Modifier.fillMaxSize()) {
    BackBar(null, onBack)
    LongCards(books, ArtworkShape.FrontPage, { Nothing(books.value?.text("message").orEmpty()) }, head = {
        Column(Modifier.padding(top = 8.dp)) {
            Text(name, TextRole.TitleLg, heading = true)
            val authors = books[0]?.takeIf { isSeries }?.text("authorsText").orEmpty()
            Quiet(dotted(authors, books.total?.takeIf { it > 0 }?.let { pluralStringResource(R.plurals.books, it, it) }.orEmpty()))
        }
    }) { BookCard(it, ways, line = it.text(if (isSeries) "numberText" else "seriesText")) }
}

/** A book: its head stays above the chapters, of which the one is in sight that the member stopped in. */
@Composable
fun BookPage(shown: Shown, ways: Ways, onBack: () -> Unit) = SpokenPage(shown, onBack) { book ->
    var isOpen by rememberSaveable { mutableStateOf(false) }
    val chapters = book.items("chapters")
    val shares = book.text("sharesText")
    val current = chapters.indexOfFirst { it.isTrue("current") } + if (shares.isEmpty()) 0 else 1
    HeadedPage(onBack, { back ->
        SpokenHead(book.title, { BookCover(book) }, back, { isOpen = true }, { LoveAndRead(book, ways, it) }, DpSize(40.dp, 60.dp)) {
            Authors(book, ways)
            Quiet(book.text("stateText"))
        }
    }) { first ->
        LazyColumn(Modifier.fillMaxSize(), rememberLazyListState(if (first == null) firstShown(current) else 0), rowPadding) {
            if (first != null) item("head") { Box(Modifier.acrossPage()) { first() } }
            if (chapters.isEmpty() || !book.isTrue("isReadable")) {
                val message = if (book.isTrue("isReadable")) R.string.book_no_chapters else R.string.book_not_readable
                item("nothing") { Box(Modifier.acrossPage()) { Nothing(stringResource(message)) } }
            } else {
                if (shares.isNotEmpty()) item("shares") { SharesHead(shares) }
                items(chapters, { it.text("index") }) { chapter ->
                    Box(Modifier.padding(bottom = 2.dp)) {
                        ChapterRow(chapter, chapter.isTrue("current"), { ways.open(readerAt(book.id, it)) })
                    }
                }
            }
        }
    }
    if (isOpen) BookDetails(book, ways) { isOpen = false }
}

@Composable
private fun LoveAndRead(book: Item, ways: Ways, modifier: Modifier) = Row(modifier, Arrangement.spacedBy(8.dp), Alignment.CenterVertically) {
    val isFavorite = book.isTrue("favorite")
    IconButton(Lucide.Star, stringResource(R.string.favorite), { ways.music.setFavorite("book", book.id, !isFavorite) }, on = isFavorite, solid = isFavorite)
    if (book.isTrue("isReadable")) {
        // It takes what the line has left where that is its own.
        Button(book.text("openText"), { ways.open(Page.BookReader(book.id)) }, Modifier.weight(1f, fill = modifier != Modifier), ButtonKind.Primary)
    }
}

/** One author is the way to their books. */
@Composable
private fun Authors(book: Item, ways: Ways) {
    val only = book.texts("authors").singleOrNull() ?: return Quiet(book.text("authorsText"))
    HeadLink(only) { ways.open(Page.BookAuthor(only)) }
}

@Composable
private fun BookDetails(book: Item, ways: Ways, onClose: () -> Unit) {
    val open = { page: Page ->
        onClose()
        ways.open(page)
    }
    SpokenDetails(book.title, { BookCover(book) }, onClose, {
        Quiet(book.text("factsText"))
        Quiet(book.text("problemText"))
    }, DpSize(96.dp, 144.dp)) {
        for (author in book.texts("authors")) NameRow(author, stringResource(R.string.author)) { open(Page.BookAuthor(author)) }
        val series = book.text("series")
        if (series.isNotEmpty()) NameRow(series, dotted(stringResource(R.string.book_series), book.text("numberText"))) { open(Page.SeriesOfBooks(series)) }
        val marks = book.items("readMarks")
        if (marks.isNotEmpty()) {
            Box(Modifier.padding(horizontal = 4.dp)) {
                Actions {
                    for (mark in marks) {
                        Button(mark.text("label"), {
                            onClose()
                            ways.personal.books.setRead(book.id, mark.isTrue("read"))
                        })
                    }
                }
            }
        }
        val description = book.text("description")
        if (description.isNotEmpty()) Text(description, TextRole.Body, Modifier.padding(horizontal = 12.dp, vertical = 8.dp))
    }
}
