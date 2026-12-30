package app.baander.reading

import androidx.compose.runtime.Stable
import app.baander.core.ClientCore
import app.baander.core.GroupedList
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.News
import app.baander.core.Shown
import app.baander.core.dateWords
import app.baander.core.perform
import app.baander.core.shown
import app.baander.listening.Browsed
import kotlinx.coroutines.CoroutineScope
import kotlinx.serialization.json.JsonObject

/** The magazines and newspapers of an account. Each list is read when its page opens, and stays for the way back. */
class ReadingModel(private val core: ClientCore, private val news: News) {
    private val dates by lazy { dateWords() }

    val begun by lazy { core.shown("reading.continueReading", "limit" to SHELF, "dates" to dates) }
    val somePublications by lazy { core.shown("reading.publications", "limit" to SHELF, "dates" to dates) }
    val titles by lazy { LongList(core, "reading.publications", "dates" to dates, size = 48) }

    fun publication(id: String) = PublicationModel(core, id, dates)
    fun issue(id: String) = core.shown("reading.issue", "issueId" to id, "dates" to dates)

    /** The pages of all issues that have the [words]. */
    fun pagesWith(words: String) = core.shown("reading.search", "q" to words, "dates" to dates)

    /** The titles and issues whose names match the [words], at [most] so many of each. */
    fun namedLike(words: String, most: Int) =
        core.shown("search.reading", "q" to words, "titles" to most, "issues" to most, "dates" to dates)

    /** What the member does with bookmarks, and those in all issues, the newest first. */
    val marks = Marks(core, news)
    val bookmarks by lazy { Browsed(core, "reading.allMarks", dates = dates) }

    fun reader(id: String, page: Int, words: String, scope: CoroutineScope, left: LeftPage?) =
        ReaderModel(core, scope, id, page, words, dates, left, marks)

    fun setRead(issue: String, read: Boolean) = news.work { core.perform("reading.setRead", "issueId" to issue, "read" to read) }

    private companion object {
        const val SHELF = 20
    }
}

/** A magazine or a newspaper, and its issues under their years, the newest first. */
@Stable
class PublicationModel(core: ClientCore, id: String, dates: JsonObject) {
    val publication = core.shown("reading.publication", "publicationId" to id, "dates" to dates)
    val years = GroupedList(core, "reading.issuesByYear", "publicationId" to id, "dates" to dates, members = "issues")
}

/** The title that an issue belongs to. */
val Item.publication get() = item("publication") ?: Item()
