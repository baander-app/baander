package app.baander.listening

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.GroupedList
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.News
import app.baander.core.Reading
import app.baander.core.call
import app.baander.core.dateWords
import app.baander.core.perform
import app.baander.core.shown
import app.baander.core.utcOffset
import app.baander.playing.Playing
import kotlinx.coroutines.Job
import kotlinx.serialization.json.JsonObject

/** The audiobooks and podcasts of an account. Each list is read when its page opens, and stays for the way back. */
class ListeningModel(private val core: ClientCore, private val news: News, private val playing: Playing, private val isAdministrator: Boolean) {
    private val dates by lazy { dateWords() }

    val begunBooks by lazy { core.shown("audiobooks.continueListening", "limit" to SHELF) }
    val newestBooks by lazy { core.shown("audiobooks.books", "sort" to Order.Newest.key, "limit" to SHELF) }
    val someSeries by lazy { core.shown("audiobooks.series", "limit" to SHELF) }
    val someAuthors by lazy { core.shown("audiobooks.authors", "limit" to SHELF) }
    val books by lazy { Browsed(core, "audiobooks.books", listOf(Order.Title, Order.Author, Order.Newest)) }
    val authors by lazy { Browsed(core, "audiobooks.authors") }
    val series by lazy { Browsed(core, "audiobooks.series") }

    fun booksBy(author: String) = LongList(core, "audiobooks.books", "author" to author, size = 48)
    fun booksOf(series: String) = LongList(core, "audiobooks.books", "series" to series, size = 48)
    fun book(id: String) = core.shown("audiobooks.book", "audiobookId" to id)

    val begunEpisodes by lazy { core.shown("podcasts.continueListening", "limit" to SHELF, "dates" to dates) }
    val someShows by lazy { core.shown("podcasts.shows", "sort" to Order.NewestEpisode.key, "limit" to SHELF) }
    val newestEpisodes by lazy { LongList(core, "podcasts.episodes", "dates" to dates, size = 48) }
    val shows by lazy { Browsed(core, "podcasts.shows", listOf(Order.Title, Order.NewestEpisode)) }

    /**
     * The libraries in which the member may subscribe to podcasts, and what a page without podcasts says to them. An
     * administrator reads the same as others, because this app has no page on which they could create a library.
     */
    val subscriptions by lazy { core.shown("podcasts.subscriptions") }
    val subscribing = Subscribing(core, news)
    val lists = PodcastLists(core, news)

    fun show(id: String) = ShowModel(core, news, id, dates, isAdministrator)
    fun episode(id: String) = core.shown("podcasts.episode", "episodeId" to id, "dates" to dates)

    /** Books with the [words] in what is known of them, authors and series, at [most] so many of each. */
    fun booksLike(words: String, most: Int) =
        core.shown("search.audiobooks", "q" to words, "books" to most, "authors" to most, "series" to most)

    fun podcastsLike(words: String, most: Int) =
        core.shown("search.podcasts", "q" to words, "shows" to most, "episodes" to most, "dates" to dates)

    fun isOpen(item: Item) = playing.isOpen(item)
    fun isPlaying(item: Item) = isOpen(item) && playing.playback.playing

    /** Pauses what plays, and otherwise goes on where the member stopped, in whatever app that was. */
    fun playOrPause(item: Item) {
        if (isPlaying(item)) playing.toggle() else news.work { core.perform("spoken.start", "item" to item.id) }
    }

    /** Plays from a [chapter] on. */
    fun playFrom(item: Item, chapter: Item) =
        news.work { core.perform("spoken.start", "item" to item.id, "position" to chapter.number("start")) }

    /** The core answers with nothing for the mark that is there already. */
    fun setFinished(item: Item, finished: Boolean) = news.work {
        if (item.isEpisode) {
            core.perform("podcasts.setFinished", "episodeId" to item.id, "finished" to finished)
        } else {
            core.perform("audiobooks.setFinished", "audiobookId" to item.id, "finished" to finished)
        }
    }

    private companion object {
        const val SHELF = 20
    }
}

/** An episode names its show. A book has none. */
val Item.isEpisode get() = item("show") != null
val Item.show get() = item("show") ?: Item()

/** A show with the member's choices for it, and its episodes under their seasons. */
@Stable
class ShowModel(private val core: ClientCore, private val news: News, private val id: String, private val dates: JsonObject, isAdministrator: Boolean) {
    val show = core.shown("podcasts.show", "showId" to id, "administrator" to isAdministrator, "dates" to dates, "utcOffset" to utcOffset())

    /** The speed of the shows that have none of their own. */
    val defaultSpeed = core.shown("settings.listeningSpeed")
    var words by mutableStateOf("")
        private set
    var episodes by mutableStateOf(read())
        private set

    private fun read() = GroupedList(core, "podcasts.episodesBySeason", "showId" to id, "q" to words, "dates" to dates, members = "episodes")

    /** Leaves only the episodes with the [words] in their titles. */
    fun find(words: String) {
        if (words == this.words) return
        this.words = words
        episodes = read()
    }

    fun setOrder(oldestFirst: Boolean) = news.work { core.perform("podcasts.setOrder", "showId" to id, "oldestFirst" to oldestFirst) }

    /** What the member has just chosen. Once the server has it, [before] is the reading of the show that does not say so yet. */
    private class Chosen<Value>(val value: Value, val before: Reading? = null)

    /**
     * One of the member's choices for this show, which the operation [name] changes. What they have chosen counts at once, until
     * the show has been read again or the server has refused it.
     */
    private inner class Choice<Value>(private val name: String, private val parameter: String, private val valueOf: (Item) -> Value) {
        private var latest by mutableStateOf<Chosen<Value>?>(null)

        val value: Value
            get() {
                val chosen = latest
                val counts = chosen != null && (chosen.before == null || chosen.before === show.reading)
                return if (counts) chosen.value else valueIn(show.reading)
            }

        private fun valueIn(reading: Reading) = valueOf(reading.value?.item("choice") ?: Item())

        fun choose(value: Value): Job {
            val chosen = Chosen(value)
            latest = chosen
            return news.work {
                try {
                    core.perform(name, "showId" to id, parameter to value)
                    if (latest === chosen) latest = Chosen(value, show.reading).takeIf { valueIn(show.reading) != value }
                } catch (failure: ClientFailure) {
                    if (latest === chosen) latest = null
                    throw failure
                }
            }
        }
    }

    private val ownSpeed = Choice("podcasts.setSpeed", "speed") { choice -> choice.number("speed").takeIf { it > 0 } }
    private val messages = Choice("podcasts.setMessages", "notify") { it.isTrue("notify") }

    /** The speed of this show, or null while it follows the default one. */
    val speed: Double? get() = ownSpeed.value

    /** Without a [speed] the show follows the default one again. */
    fun setSpeed(speed: Double?) = ownSpeed.choose(speed)

    /** Whether the member gets a message about new episodes of this show. */
    val hasMessages: Boolean get() = messages.value
    fun setMessages(on: Boolean) = messages.choose(on)

    /** What the member has to answer before the subscription ends, or null. */
    var question by mutableStateOf<Item?>(null)
        private set

    /** The show is gone, and its page has nothing more to show. */
    var hasEnded by mutableStateOf(false)
        private set

    /** The question names the library of the show, one of these [libraries]. */
    fun askToEnd(libraries: List<Item>) = news.work {
        question = core.call("podcasts.endQuestion", "show" to show.value?.json, "libraries" to libraries.map(Item::json))
    }

    fun keep() {
        question = null
    }

    fun end() {
        question = null
        news.work {
            core.perform("podcasts.endSubscription", "showId" to id)
            hasEnded = true
        }
    }
}
