package app.baander.books

import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.core.Item
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.Card
import app.baander.design.CardLine
import app.baander.design.ListRow
import app.baander.design.MenuItem
import app.baander.design.PassagePiece
import app.baander.design.PassageRow
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.Cover
import app.baander.library.Ways
import app.baander.library.dotted

/** The cover of a book or of a group of books, all of it. */
@Composable
internal fun BoxScope.BookCover(item: Item) = Cover(item.text("coverUrl"), item.title, whole = true)

/** Opens the book at the `place` that a chapter, a mark or a find has, with the [words] that have found it. */
internal fun readerAt(book: String, place: Item?, words: String = "", listsFinds: Boolean = false) =
    Page.BookReader(book, place?.number("section")?.toInt() ?: 0, place?.number("character")?.toInt() ?: 0, words, listsFinds)

/** The member has read it, and has not begun it again since. */
internal val Item.isFinished get() = isTrue("isRead") && !isTrue("isBegun")

/** A book with this [line] below its name, and how far the member has come. */
@Composable
internal fun BookCard(
    book: Item, ways: Ways, modifier: Modifier = Modifier, line: String = book.text("authorsText"), onClick: () -> Unit = { ways.open(Page.Book(book.id)) },
) = Card(
    book.title,
    onClick,
    modifier,
    shape = ArtworkShape.FrontPage,
    menu = { bookMenu(ways, book) },
    lines = listOf(line).filter { it.isNotEmpty() }.map { CardLine(it) } +
        listOf(book.text("stateText")).filter { it.isNotEmpty() }.map { CardLine(it, isDone = book.isFinished) },
) { BookCover(book) }

/** A press on a book that somebody has begun goes on with it. */
@Composable
internal fun BegunBookCard(book: Item, ways: Ways, modifier: Modifier) = BookCard(book, ways, modifier) { ways.open(Page.BookReader(book.id)) }

/** A book in a list, such as one that was found by its name. */
@Composable
internal fun BookRow(book: Item, ways: Ways) = ListRow(
    book.title,
    { ways.open(Page.Book(book.id)) },
    subtitle = dotted(book.text("authorsText"), book.text("stateText")),
    menu = { bookMenu(ways, book) },
    shape = ArtworkShape.FrontPage,
) { BookCover(book) }

@Composable
private fun GroupCard(group: Item, page: Page, ways: Ways, modifier: Modifier) {
    val lines = listOf(group.text("authorsText"), group.text("booksText")).filter { it.isNotEmpty() }.map { CardLine(it) }
    Card(group.title, { ways.open(page) }, modifier, shape = ArtworkShape.FrontPage, lines = lines) { BookCover(group) }
}

@Composable
internal fun AuthorCard(author: Item, ways: Ways, modifier: Modifier) = GroupCard(author, Page.BookAuthor(author.title), ways, modifier)

@Composable
internal fun SeriesCard(series: Item, ways: Ways, modifier: Modifier) = GroupCard(series, Page.SeriesOfBooks(series.title), ways, modifier)

@Composable
private fun GroupRow(group: Item, page: Page, ways: Ways) = ListRow(
    group.title, { ways.open(page) }, subtitle = dotted(group.text("authorsText"), group.text("booksText")), shape = ArtworkShape.FrontPage,
) { BookCover(group) }

@Composable
internal fun AuthorRow(author: Item, ways: Ways) = GroupRow(author, Page.BookAuthor(author.title), ways)

@Composable
internal fun SeriesRow(series: Item, ways: Ways) = GroupRow(series, Page.SeriesOfBooks(series.title), ways)

/** What can be done with a book. One that cannot be opened has no way into it. */
@Composable
internal fun bookMenu(ways: Ways, book: Item): List<MenuItem> {
    val isFavorite = book.isTrue("favorite")
    return listOfNotNull(
        MenuItem(book.text("openText")) { ways.open(Page.BookReader(book.id)) }.takeIf { book.isTrue("isReadable") },
        *book.items("readMarks").map { mark -> MenuItem(mark.text("label")) { ways.personal.books.setRead(book.id, mark.isTrue("read")) } }.toTypedArray(),
        MenuItem(stringResource(if (isFavorite) R.string.menu_remove_favorite else R.string.menu_add_favorite)) {
            ways.music.setFavorite("book", book.id, !isFavorite)
        },
        ways.entry(R.string.menu_details, Page.Book(book.id)),
    )
}

/** How far a chapter stands in from the edge for each heading that it is below. */
private val LevelIndent = 16.dp

/** What the shares of the chapters mean, above them and in line with them. */
@Composable
internal fun SharesHead(text: String, modifier: Modifier = Modifier) {
    if (text.isNotEmpty()) Text(text, TextRole.Caption, modifier.fillMaxWidth().padding(horizontal = 8.dp), BaanderTheme.colors.mutedForeground, align = TextAlign.End)
}

/** A chapter in the contents of a book, with the share of the book before it. A heading that leads nowhere takes no press. */
@Composable
internal fun ChapterRow(chapter: Item, isCurrent: Boolean, onOpen: (place: Item) -> Unit, modifier: Modifier = Modifier) {
    val place = chapter.item("place")
    ListRow(
        chapter.title,
        { place?.let(onOpen) },
        modifier.padding(start = LevelIndent * chapter.number("level").toInt()),
        time = chapter.text("shareText").ifEmpty { null },
        isSelected = isCurrent,
        wraps = true,
        enabled = place != null,
    )
}

/** What the client core says of a passage that was found: its chapter and share, and its line in the [language] of the book with the words in bold. */
@Composable
internal fun FindRow(find: Item, language: String, onOpen: () -> Unit, modifier: Modifier = Modifier) = PassageRow(
    find.title,
    find.items("line").map { PassagePiece(it.text("text"), it.isTrue("match")) },
    onOpen,
    modifier,
    isSelected = find.isTrue("shown"),
    role = TextRole.BodySm,
    language = language,
)
