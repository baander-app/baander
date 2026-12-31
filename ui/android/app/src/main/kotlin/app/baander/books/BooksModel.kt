package app.baander.books

import androidx.compose.runtime.Stable
import app.baander.Page
import app.baander.core.ClientCore
import app.baander.core.LongList
import app.baander.core.News
import app.baander.core.perform
import app.baander.core.shown
import app.baander.listening.Browsed
import app.baander.listening.Order
import app.baander.reading.Notes
import kotlinx.coroutines.CoroutineScope

/** The EPUB books of an account. Each list is read when its page opens, and stays for the way back. */
@Stable
class BooksModel(private val core: ClientCore, private val news: News, notes: Notes) {
    val begun by lazy { core.shown("books.continueReading", "limit" to SHELF) }
    val newest by lazy { core.shown("books.books", "sort" to Order.Newest.key, "limit" to SHELF) }
    val someAuthors by lazy { core.shown("books.authors", "limit" to SHELF) }
    val someSeries by lazy { core.shown("books.series", "limit" to SHELF) }
    val all by lazy { Browsed(core, "books.books", listOf(Order.Title, Order.Author, Order.Newest), narrowedBy = "loved") }
    val authors by lazy { Browsed(core, "books.authors") }
    val series by lazy { Browsed(core, "books.series") }

    fun book(id: String) = core.shown("books.book", "bookId" to id)
    fun booksBy(author: String) = LongList(core, "books.books", "author" to author, size = 48)
    fun booksOf(series: String) = LongList(core, "books.books", "series" to series, size = 48)

    /** The books that have these [words] in their text, with their best passages. */
    fun booksWith(words: String) = LongList(core, "books.search", "q" to words, size = 20)

    /** The books, authors and series whose names match the [words], at [most] so many of each. */
    fun namedLike(words: String, most: Int) = core.shown("search.books", "q" to words, "books" to most, "authors" to most, "series" to most)

    /** What the member does with bookmarks, and those in all books, the newest first. */
    val marks = BookMarks(core, news, notes)
    val bookmarks by lazy { Browsed(core, "books.allMarks") }

    fun setRead(book: String, read: Boolean) = news.work { core.perform("books.setRead", "bookId" to book, "read" to read) }

    fun reader(page: Page.BookReader, scope: CoroutineScope, hasReadOn: Boolean, textSize: Int) = BookReaderModel(core, scope, page, hasReadOn, textSize, marks)

    private companion object {
        const val SHELF = 20
    }
}
