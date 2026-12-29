package app.baander.reading

import androidx.compose.runtime.Stable
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.News
import app.baander.core.Reading
import app.baander.core.Shown
import app.baander.core.Watched
import app.baander.core.perform
import app.baander.core.shown
import app.baander.core.watch
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.onEach
import kotlinx.serialization.json.JsonObject

/** The magazines and newspapers of an account. Each list is read when its page opens, and stays for the way back. */
class ReadingModel(private val core: ClientCore, private val news: News) {
    private val dates by lazy { dateWords() }

    val begun by lazy { core.shown("reading.continueReading", "limit" to SHELF, "dates" to dates) }
    val somePublications by lazy { core.shown("reading.publications", "limit" to SHELF, "dates" to dates) }
    val titles by lazy { LongList(core, "reading.publications", "dates" to dates, size = 48) }

    fun publication(id: String) = PublicationModel(core, id, dates)
    fun issue(id: String) = core.shown("reading.issue", "issueId" to id, "dates" to dates)
    fun reader(id: String, scope: CoroutineScope, left: LeftPage?) = ReaderModel(core, scope, id, dates, left)

    fun setRead(issue: String, read: Boolean) = news.work { core.perform("reading.setRead", "issueId" to issue, "read" to read) }

    private companion object {
        const val SHELF = 20
    }
}

/** A magazine or a newspaper, and its issues under their years, the newest first. */
@Stable
class PublicationModel(core: ClientCore, id: String, dates: JsonObject) {
    val publication = core.shown("reading.publication", "publicationId" to id, "dates" to dates)

    private val watched = core.watch<Reading>("reading.issuesByYear", "publicationId" to id, "limit" to PART, "dates" to dates)

    /**
     * The core begins with the first part for somebody who comes back. What they saw before stays until as many issues are
     * there again.
     */
    val years: Shown = Shown(
        Watched(watched.onEach { if (isShort(it) && !it.loadingMore) watched.more() }, watched.retry, watched.refresh, watched.more),
        isWhole = { !it.loading && !isShort(it) },
    )

    /** How many issues are there, and how many follow them on the server. */
    val count get() = countOf(years.reading)
    val awaited get() = if (years.reading.complete) 0 else (years.reading.total - count).coerceAtLeast(0)

    /** Why there are no issues, or not the next ones. */
    val problem get() = years.failure ?: years.reading.moreFailure

    fun more() {
        if (years.reading.run { isAnswered && !complete && !loadingMore && moreFailure == null }) watched.more()
    }

    fun retry() = if (years.failure != null) years.retry() else watched.more()

    private fun isShort(reading: Reading) = reading.run { isAnswered && !complete && moreFailure == null } && countOf(reading) < count

    private fun countOf(reading: Reading) = reading.rows.sumOf { it.items("issues").size }

    private companion object {
        /** The most that the server gives at once. */
        const val PART = 100
    }
}

/** The title that an issue belongs to. */
val Item.publication get() = item("publication") ?: Item()
