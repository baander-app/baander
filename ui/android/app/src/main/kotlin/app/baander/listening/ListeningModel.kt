package app.baander.listening

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.core.ClientCore
import app.baander.core.GroupedList
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.News
import app.baander.core.dateWords
import app.baander.core.perform
import app.baander.core.shown
import app.baander.playing.Playing
import kotlinx.serialization.json.JsonObject

/** The audiobooks and podcasts of an account. Each list is read when its page opens, and stays for the way back. */
class ListeningModel(private val core: ClientCore, private val news: News, private val playing: Playing) {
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

    fun show(id: String) = ShowModel(core, news, id, dates)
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
class ShowModel(private val core: ClientCore, private val news: News, private val id: String, private val dates: JsonObject) {
    val show = core.shown("podcasts.show", "showId" to id)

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

    /** Without a [speed] the show follows the default one again. */
    fun setSpeed(speed: Double?) = news.work { core.perform("podcasts.setSpeed", "showId" to id, "speed" to speed) }
}
