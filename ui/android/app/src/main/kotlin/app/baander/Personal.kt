package app.baander

import android.view.KeyEvent
import android.view.View
import androidx.lifecycle.ViewModel
import app.baander.books.BooksModel
import app.baander.core.ClientCore
import app.baander.core.LongList
import app.baander.core.News
import app.baander.library.AlbumModel
import app.baander.library.ArtistModel
import app.baander.library.Covers
import app.baander.library.LibraryModel
import app.baander.library.MovieModel
import app.baander.library.MusicActions
import app.baander.library.PlaylistModel
import app.baander.library.PlaylistPicker
import app.baander.library.SeriesModel
import app.baander.library.Viewing
import app.baander.listening.ListeningModel
import app.baander.notifications.NotificationsModel
import app.baander.playing.Playing
import app.baander.reading.LeftPage
import app.baander.reading.Notes
import app.baander.reading.ReadingModel
import app.baander.reading.WordSearch
import app.baander.search.SearchModel
import app.baander.settings.SettingsModel
import app.baander.start.VerifyEmailModel
import app.baander.viewing.FilmModel
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel

/**
 * What the pages of one account show and do, for as long as the [scope] is there. Its pictures take [pictureMemory] bytes at
 * most. On a TV [isShared] says that several people use the device. [isAdministrator] is the account's role when they begin.
 */
class Personal(
    private val core: ClientCore, private val account: String, val scope: CoroutineScope, pictureMemory: Int, val isShared: Boolean = false,
    isAdministrator: Boolean = false,
) {
    val news = News(scope)
    val covers = Covers(core, scope, pictureMemory)
    val playing = Playing(core, news)
    val music = MusicActions(core, news, account)
    val viewing = Viewing(core, news)
    val film = FilmModel(core, news)
    val notes = Notes(news)
    val reading = ReadingModel(core, news, notes)
    val books = BooksModel(core, news, notes)
    val listening = ListeningModel(core, news, playing, isAdministrator)
    val picker = PlaylistPicker(core, music, account)
    val verifyEmail = VerifyEmailModel(core, scope)
    val library = LibraryModel(core, account, isShared)
    val search = SearchModel(core, library, reading, books, listening, isShared)
    val settings = SettingsModel(core, scope)
    val notifications = NotificationsModel(core, news, scope)

    private val details = mutableMapOf<Page, Any>()

    fun album(page: Page.Album) = detail(page) { AlbumModel(core, page.id) }
    fun artist(page: Page.Artist) = detail(page) { ArtistModel(core, page.id) }
    fun playlist(page: Page.Playlist) = detail(page) { PlaylistModel(core, news, page.id, account) }
    fun genre(page: Page.Genre) =
        detail(page) { LongList(core, "library.albums", "genre" to page.slug, "sort" to "title", "order" to "asc", size = 48) }
    fun movie(page: Page.Movie) = detail(page) { MovieModel(core, page.id) }
    fun movieGenre(page: Page.MovieGenre) = detail(page) { LongList(core, "movies.list", "genre" to page.slug, "sort" to "title_asc", size = 48) }
    fun series(page: Page.Series) = detail(page) { SeriesModel(core, page.id) }
    fun publication(page: Page.Publication) = detail(page) { reading.publication(page.id) }
    fun issue(page: Page.Issue) = detail(page) { reading.issue(page.id) }

    fun audiobook(page: Page.Audiobook) = detail(page) { listening.book(page.id) }
    fun author(page: Page.Author) = detail(page) { listening.booksBy(page.name) }
    fun bookSeries(page: Page.BookSeries) = detail(page) { listening.booksOf(page.name) }
    fun podcastShow(page: Page.PodcastShow) = detail(page) { listening.show(page.id) }
    fun podcastEpisode(page: Page.PodcastEpisode) = detail(page) { listening.episode(page.id) }

    fun pageSearch(page: Page.PageSearch) = detail(page) { WordSearch(reading, books, page.words) }

    fun book(page: Page.Book) = detail(page) { books.book(page.id) }
    fun booksOfAuthor(page: Page.BookAuthor) = detail(page) { books.booksBy(page.name) }
    fun booksOfSeries(page: Page.SeriesOfBooks) = detail(page) { books.booksOf(page.name) }

    /** Android has kept which page of the issue somebody has [left], unless it is still open. */
    fun reader(page: Page.Reader, left: LeftPage?) = detail(page) { reading.reader(page.id, page.page, page.words, scope, left) }

    /**
     * A book that is open for as long as its page is there. Android has kept whether somebody [has read on][hasReadOn] in it, and
     * [textSize] is that of the device in percent.
     */
    fun bookReader(page: Page.BookReader, hasReadOn: Boolean, textSize: Int) = detail(page) { books.reader(page, scope, hasReadOn, textSize) }

    /** The pages of an issue or of a book lie over everything else. */
    var isReading = false
        private set

    @Suppress("UNCHECKED_CAST")
    private fun <Model : Any> detail(page: Page, make: () -> Model) = details.getOrPut(page, make) as Model

    /** Keeps what the pages have shown that Back leads to, and nothing of the others. */
    fun keepOnly(pages: List<Any>) {
        for (page in details.keys - pages.toSet()) (details.remove(page) as? AutoCloseable)?.close()
        isReading = (pages.lastOrNull() as? Page)?.isReader == true
    }
}

/** Holds the models of the account that is signed in. The next one gets new ones, and so nothing of what the first has seen. */
class PersonalModels(private val core: ClientCore, private val pictureMemory: Int, private val isShared: Boolean = false) : ViewModel() {
    private var owner: Any? = null
    private var current: Personal? = null

    /** On a TV each [turn] of a member is another owner, because the core ends what the one before has followed. */
    fun of(account: String, turn: Any = account, isAdministrator: Boolean = false): Personal {
        current?.takeIf { turn == owner }?.let { return it }
        forget()
        owner = turn
        val scope = CoroutineScope(SupervisorJob() + Dispatchers.Main.immediate)
        return Personal(core, account, scope, pictureMemory, isShared, isAdministrator).also { current = it }
    }

    /** What plays for the account that is signed in. */
    val playing get() = current?.playing

    /** Whether the account that is signed in has a use for this key of a keyboard. */
    fun takes(event: KeyEvent, focused: View?): Boolean = current?.takes(event, focused) == true

    /** Lets go of everything, the pictures in memory too, once nobody is signed in. */
    fun forget() {
        current?.scope?.cancel()
        current = null
    }

    override fun onCleared() = forget()
}
