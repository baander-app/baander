package app.baander.reading

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.R
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.call
import app.baander.core.perform

/** What a member does with their bookmarks, in an open issue and in the list of all of them. */
@Stable
class Marks(private val core: ClientCore, private val news: News) {
    /** The note about a page that the member is writing. It begins with what is there. */
    class Writing(val issue: String, val page: Int, val note: String)

    var writing by mutableStateOf<Writing?>(null)
        private set

    fun set(issue: String, page: Int) = news.work {
        val answer = core.call<Item>("reading.setBookmark", "issueId" to issue, "page" to page)
        news.tell(answer.text("message"), action = R.string.note_add) { write(issue, page, "") }
    }

    /** Its [note] comes back with it. */
    fun remove(issue: String, page: Int, note: String) = news.work {
        val answer = core.call<Item>("reading.removeMark", "issueId" to issue, "page" to page, "note" to note)
        news.tell(answer.text("message")) {
            answer.item("restore")?.let { restore -> news.work { core.perform("reading.setBookmark", restore.json) } }
        }
    }

    fun write(issue: String, page: Int, note: String) {
        writing = Writing(issue, page, note)
    }

    fun stopWriting() {
        writing = null
    }

    /** Throws a ClientFailure when the server does not take the note. */
    suspend fun save(written: Writing, note: String) {
        val answer = core.call<Item>("reading.setBookmark", "issueId" to written.issue, "page" to written.page, "note" to note)
        if (writing === written) writing = null
        news.tell(answer.text("message"))
    }
}
