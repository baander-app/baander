package app.baander.reading

import androidx.compose.runtime.Stable
import app.baander.R
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.call
import app.baander.core.perform

/** What a member does with their bookmarks and highlights, in an open issue and in the list of all of them. */
@Stable
class Marks(private val core: ClientCore, private val news: News, private val notes: Notes) {
    fun set(issue: String, page: Int) = news.work {
        val answer = core.call<Item>("reading.setBookmark", "issueId" to issue, "page" to page)
        news.tell(answer.text("message"), action = R.string.note_add) { write(issue, page, "") }
    }

    /** Its [note] comes back with it. */
    fun remove(issue: String, page: Int, note: String) = removed("issueId" to issue, "page" to page, "note" to note)
    fun removeHighlight(issue: String, id: String) = removed("issueId" to issue, "markId" to id)

    private fun removed(vararg mark: Pair<String, Any?>) = news.work {
        val answer = core.call<Item>("reading.removeMark", *mark)
        news.tell(answer.text("message")) {
            answer.item("restore")?.let { restore -> news.work { core.perform("reading.restoreMark", restore.json) } }
        }
    }

    /** Highlights the words that are selected in the open issue. */
    fun highlight(color: String) = news.work { core.perform("reading.highlight", "color" to color) }
    fun recolor(issue: String, id: String, color: String) =
        news.work { core.perform("reading.changeMark", "issueId" to issue, "markId" to id, "color" to color) }

    fun write(issue: String, page: Int, note: String) =
        notes.writeOnPage(page, note) { core.call("reading.setBookmark", "issueId" to issue, "page" to page, "note" to it) }

    /** For the highlight [id]. */
    fun write(issue: String, page: Int, id: String, note: String) =
        notes.writeOnPage(page, note) { core.call("reading.changeMark", "issueId" to issue, "markId" to id, "note" to it) }

    /** For the words that are selected in the open issue. With the note they become a highlight in the first color. */
    fun writeForSelected(page: Int) = notes.writeOnPage(page, "") { core.call("reading.highlight", "color" to "yellow", "note" to it) }
}
