package app.baander.reading

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.Page
import app.baander.core.ClientCore
import app.baander.core.GroupedList
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.News
import app.baander.core.call
import app.baander.core.dateWords
import app.baander.core.failing
import app.baander.core.perform
import app.baander.core.shown
import app.baander.core.watch
import app.baander.listening.Browsed
import kotlinx.coroutines.CoroutineScope
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

/** The magazines, newspapers and comics of an account. Each list is read when its page opens, and stays for the way back. */
@Stable
class ReadingModel(private val core: ClientCore, private val news: News, notes: Notes) {
    private val dates by lazy { dateWords() }

    val begun by lazy { core.shown("reading.continueReading", "limit" to SHELF, "dates" to dates) }
    val somePublications by lazy { core.shown("reading.publications", "limit" to SHELF, "lovedFirst" to true, "dates" to dates) }
    val titles by lazy { LongList(core, "reading.publications", "dates" to dates, size = 48) }

    fun publication(id: String) = PublicationModel(core, news, id, dates)
    fun issue(id: String) = core.shown("reading.issue", "issueId" to id, "dates" to dates)

    /** The pages of all issues that have the [words]. */
    fun pagesWith(words: String) = core.shown("reading.search", "q" to words, "dates" to dates)

    /** The titles and issues whose names match the [words], at [most] so many of each. */
    fun namedLike(words: String, most: Int) =
        core.shown("search.reading", "q" to words, "titles" to most, "issues" to most, "dates" to dates)

    /** What the member does with bookmarks, and those in all issues, the newest first. */
    val marks = Marks(core, news, notes)
    val bookmarks by lazy { Browsed(core, "reading.allMarks", dates = dates) }

    fun reader(page: Page.Reader, scope: CoroutineScope, left: LeftPage?) = ReaderModel(core, scope, page, dates, left, marks)

    fun setRead(issue: String, read: Boolean) = news.work { core.perform("reading.setRead", "issueId" to issue, "read" to read) }

    /** The title of which the member wants to have read all issues, while they are asked whether they are sure. */
    var finishing by mutableStateOf<Item?>(null)

    /** The way back is there for as long as the notice. */
    fun markAllRead(publication: Item) = news.work {
        val answer = core.call<Item>("reading.markAllRead", "publicationId" to publication.id)
        val restore = answer.item("restore")
        news.tell(answer.text("message"), onAction = if (restore == null) null else ({ undoAllRead(restore) }))
    }

    private fun undoAllRead(restore: Item) = news.work { news.tell(core.call("reading.undoAllRead", restore.json, Item.serializer()).text("message")) }

    private companion object {
        const val SHELF = 20
    }
}

/**
 * The state `reading.issueView`: how the member looks at the issues of every title on this device. Comics have an [order] of
 * their own. It is empty until it is known.
 */
@Serializable
data class IssueView(
    val order: String = "",
    val unread: Boolean = false,
    val orderChoices: List<Reader.ViewChoice> = emptyList(),
    val unreadLabel: String = "",
)

/** A magazine, a newspaper or a comic, and its issues under their years. */
@Stable
class PublicationModel(private val core: ClientCore, private val news: News, private val id: String, private val dates: JsonObject) {
    val publication = core.shown("reading.publication", "publicationId" to id, "dates" to dates)

    var view by mutableStateOf(IssueView())
        private set

    /** The issues in the order and the choice of the [view]. Null until that is known. */
    var years by mutableStateOf<GroupedList?>(null)
        private set

    /** Keeps the [view] of titles of this [kind] current for as long as the caller runs, and begins the list anew when it has changed. */
    suspend fun followView(kind: String) = core.watch<IssueView>("reading.issueView", "kind" to kind).failing { IssueView() }.collect { next ->
        if (next.order.isEmpty()) return@collect
        if (years == null || next.order != view.order || next.unread != view.unread) years = issues(next)
        view = next
    }

    /** The way on in the issue that the member read last, or nothing. It [awaitsBegun] until the server has said which. */
    var begun by mutableStateOf<Item?>(null)
        private set
    var awaitsBegun by mutableStateOf(true)
        private set

    /** Keeps [begun] current for as long as the caller runs. The core asks the server only where some were [started]. */
    suspend fun followBegun(started: Int) =
        core.watch<Item>("reading.begunIssue", "publicationId" to id, "startedCount" to started, "dates" to dates).failing { Item() }.collect {
            begun = it.item("value")?.item("offer")
            awaitsBegun = it.isTrue("loading") && it.item("value") == null
        }

    private fun issues(view: IssueView) = GroupedList(
        core, "reading.issuesByYear", "publicationId" to id, "order" to view.order, "unread" to view.unread, "dates" to dates, members = "issues",
    )

    fun sortBy(kind: String, order: String) = news.work { core.perform("reading.setIssueView", "kind" to kind, "order" to order) }
    fun showUnreadOnly(unread: Boolean) = news.work { core.perform("reading.setIssueView", "unread" to unread) }
}

/** The title that an issue belongs to. */
val Item.publication get() = item("publication") ?: Item()
