package app.baander.books

import androidx.compose.runtime.Stable
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.call
import app.baander.core.perform
import app.baander.reading.Notes
import app.baander.reading.isHighlight

/** Which bookmark or highlight is meant: by its [id], or by its [key] while the server has yet to give it one. */
class WhichMark(book: String, key: String, id: String) {
    internal val name = "$book/${id.ifEmpty { key }}"
    internal val parameters = arrayOf<Pair<String, Any?>>("bookId" to book, "key" to key, "markId" to id.ifEmpty { null })
}

private val Item.which get() = WhichMark(text("bookId"), text("key"), text("markId"))

/** What a member does with their bookmarks and highlights in the open book and in the list of those in all books. */
@Stable
class BookMarks(private val core: ClientCore, private val news: News, private val notes: Notes) {
    /** Sets a bookmark at the first words in sight of the open book, or of one [page] of two, or removes all that are there. */
    fun switchBookmark(page: Int? = null) = news.work {
        val answer = core.call<Item>("books.switchBookmark", "page" to page)
        // The ribbon of a new one says enough, and offers the note.
        if (answer.item("mark") == null) tellRemoved(answer) else news.clear()
    }

    fun remove(mark: Item) = remove(mark.which)
    fun remove(which: WhichMark) = news.work { tellRemoved(core.call("books.removeMark", *which.parameters)) }

    /** What was removed comes back with its notes. */
    private fun tellRemoved(answer: Item) = news.tell(answer.text("message")) {
        answer.item("restore")?.let { restore -> news.work { core.perform("books.restoreMarks", restore.json) } }
    }

    /** Highlights the words that are selected in the open book. */
    fun highlight(color: String) = news.work { core.perform("books.highlight", "color" to color) }
    fun recolor(which: WhichMark, color: String) = news.work { core.perform("books.changeMark", *which.parameters, "color" to color) }

    fun write(mark: Item) =
        if (mark.isHighlight) write(mark.which, mark.title, mark.text("note"), mark.text("text")) else write(mark.which, mark.title, mark.text("note"), "") { remove(mark) }

    /** That of a bookmark can go with it, for which there is [onRemove]. */
    fun write(which: WhichMark, title: String, note: String, passage: String, onRemove: (() -> Unit)? = null) =
        notes.writeAt(which.name, title, note, passage, onRemove) { core.call("books.changeMark", *which.parameters, "note" to it) }

    /** For the words that are selected in the open book, which are called [title]. With the note they become a highlight in the first color. */
    fun writeForSelected(book: String, title: String, passage: String) = notes.writeAt("$book/$title/$passage", title, "", passage) { core.call("books.highlight", "color" to "yellow", "note" to it) }
}
