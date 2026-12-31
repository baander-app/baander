package app.baander.books

import androidx.compose.runtime.Stable
import app.baander.R
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.call
import app.baander.core.perform
import app.baander.reading.Notes

/** What a member does with their bookmarks and highlights in the open book and in the list of those in all books. */
@Stable
class BookMarks(private val core: ClientCore, private val news: News, private val notes: Notes) {
    /** Sets a bookmark at the first words in sight of the open book, or removes all that are in sight. */
    fun switchBookmark() = news.work {
        val answer = core.call<Item>("books.switchBookmark")
        val mark = answer.item("mark")
        if (mark == null) tellRemoved(answer) else news.tell(answer.text("message"), action = R.string.note_add) { write(mark) }
    }

    fun remove(book: String, key: String) = news.work { tellRemoved(core.call("books.removeMark", "bookId" to book, "key" to key)) }

    /** What was removed comes back with its notes. */
    private fun tellRemoved(answer: Item) = news.tell(answer.text("message")) {
        answer.item("restore")?.let { restore -> news.work { core.perform("books.restoreMarks", restore.json) } }
    }

    /** Highlights the words that are selected in the open book. */
    fun highlight(color: String) = news.work { core.perform("books.highlight", "color" to color) }
    fun recolor(book: String, key: String, color: String) = news.work { core.perform("books.changeMark", "bookId" to book, "key" to key, "color" to color) }

    fun write(mark: Item) = write(mark.text("bookId"), mark.text("key"), mark.title, mark.text("note"))
    fun write(book: String, key: String, title: String, note: String) =
        notes.writeAt(title, note) { core.call("books.changeMark", "bookId" to book, "key" to key, "note" to it) }

    /** For the words that are selected in the open book, which are called [title]. With the note they become a highlight in the first color. */
    fun writeForSelected(title: String) = notes.writeAt(title, "") { core.call("books.highlight", "color" to "yellow", "note" to it) }
}
