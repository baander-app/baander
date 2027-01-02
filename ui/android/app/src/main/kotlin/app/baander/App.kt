package app.baander

import androidx.compose.foundation.background
import androidx.compose.foundation.isSystemInDarkTheme
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveableStateHolder
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.unit.Dp
import androidx.navigation3.runtime.NavKey
import androidx.navigation3.runtime.rememberNavBackStack
import app.baander.books.BookAuthorsPage
import app.baander.books.BookPage
import app.baander.books.BookReaderPage
import app.baander.books.BookSeriesPage
import app.baander.books.BooksOfPage
import app.baander.core.Account
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.library.AlbumCard
import app.baander.library.AlbumPage
import app.baander.library.ArtistPage
import app.baander.library.CountriesPage
import app.baander.library.GenrePage
import app.baander.library.Kind
import app.baander.library.LibraryPage
import app.baander.library.MovieCard
import app.baander.library.MoviePage
import app.baander.library.Place
import app.baander.library.PlaylistPage
import app.baander.library.Section
import app.baander.library.SeriesPage
import app.baander.library.Ways
import app.baander.listening.AudiobookPage
import app.baander.listening.BooksPage
import app.baander.listening.PodcastEpisodePage
import app.baander.listening.PodcastShowPage
import app.baander.notifications.NotificationKindsPage
import app.baander.notifications.NotificationsPage
import app.baander.reading.IssuePage
import app.baander.reading.PageSearchPage
import app.baander.reading.PublicationPage
import app.baander.reading.ReaderPage
import app.baander.settings.AppearanceModel
import app.baander.settings.AppearancePage
import app.baander.settings.DevicesPage
import app.baander.settings.EqualizerPage
import app.baander.settings.QualityLimitPage
import app.baander.settings.SettingsPage
import app.baander.settings.WithoutEffectPage
import app.baander.start.NoKeysPage
import app.baander.start.StartModel
import app.baander.start.StartPages
import app.baander.start.VerifyEmailPage
import app.baander.viewing.FilmDoor
import app.baander.viewing.FilmPage
import kotlinx.coroutines.flow.drop
import kotlinx.serialization.Serializable

/** A page for somebody who is signed in. */
@Serializable
sealed interface Page : NavKey {
    /** The library, with the kinds of media along its lower edge. Every other page lies over it. */
    @Serializable data object Home : Page
    @Serializable data class Album(val id: String) : Page
    @Serializable data class Artist(val id: String) : Page
    @Serializable data class Playlist(val id: String) : Page
    @Serializable data class Genre(val slug: String, val name: String) : Page
    @Serializable data class Movie(val id: String) : Page
    @Serializable data class MovieGenre(val slug: String, val name: String) : Page
    @Serializable data class Series(val id: String) : Page

    /** A magazine, a newspaper or a comic with its issues. */
    @Serializable data class Publication(val id: String) : Page
    @Serializable data class Issue(val id: String) : Page

    @Serializable data class Audiobook(val id: String) : Page

    /** The books of an author or a series, which the server knows by their names. */
    @Serializable data class Author(val name: String) : Page
    @Serializable data class BookSeries(val name: String) : Page
    @Serializable data class PodcastShow(val id: String) : Page
    @Serializable data class PodcastEpisode(val id: String) : Page

    /** The pages of all issues that have these words, and the passages of all books, which come first with [inBooks]. */
    @Serializable data class PageSearch(val words: String, val inBooks: Boolean = false) : Page

    /** An EPUB book, and the books of an author or a series, which the server knows by their names. */
    @Serializable data class Book(val id: String) : Page
    @Serializable data class BookAuthor(val name: String) : Page
    @Serializable data class SeriesOfBooks(val name: String) : Page
    @Serializable data object BookAuthors : Page
    @Serializable data object AllSeriesOfBooks : Page

    /**
     * The pages of a book, which have the whole window. It opens at a [character] of a [section], or without one where the
     * member stopped. The [words] that have found the place are marked, and with [listsFinds] all their finds are listed.
     */
    @Serializable data class BookReader(
        val id: String, val section: Int = 0, val character: Int = 0, val words: String = "", val listsFinds: Boolean = false,
    ) : Page

    /**
     * The pages of an issue, which have the whole window. It opens at a [page] that was found by its [words], or that a
     * bookmark names, or with 0 where the member stopped. The highlight with the id of a [mark] comes into sight.
     */
    @Serializable data class Reader(val id: String, val page: Int = 0, val words: String = "", val mark: String = "") : Page
    @Serializable data object Countries : Page

    /** The notifications of the member, and the choice of their kinds. */
    @Serializable data object Notifications : Page
    @Serializable data object NotificationKinds : Page
    @Serializable data object Settings : Page
    @Serializable data object QualityLimit : Page
    @Serializable data object Equalizer : Page
    @Serializable data object WithoutEffect : Page
    @Serializable data object Appearance : Page
    @Serializable data object Devices : Page

    /** The film or the episode that this device has open, or had open when Android ended the app. */
    @Serializable data object Film : Page

    /** It shows the pages of an issue or of a book. */
    val isReader get() = this is Reader || this is BookReader
}

/** Draws the film that plays. Texts of the film stand above what the page has [covered] along the lower edge. */
typealias FilmPicture = @Composable (modifier: Modifier, covered: Dp) -> Unit

/** The app on a phone or tablet, which belongs to one person. */
@Composable
fun App(start: StartModel, appearance: AppearanceModel, personalModels: PersonalModels, filmPicture: FilmPicture) {
    val look = appearance.look
    val mood = look.moodShown(isSystemInDarkTheme())
    BaanderTheme(mood, look.accent) {
        Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background)) {
            val pages = rememberNavBackStack(Page.Home)
            // Keeps where a person was in the library while they look at another server.
            val left = rememberSaveableStateHolder()
            val session = start.session ?: return@Box
            val account = session.account.takeIf { session.signedIn }
            val keyProblem = start.keyProblem
            when {
                account == null && keyProblem != null -> NoKeysPage(keyProblem)
                account == null || start.isChoosingServer -> StartPages(start)
                else -> {
                    val personal = remember(account.id) { personalModels.of(account.id, isAdministrator = account.admin) }
                    if (account.awaitsVerification) return@Box VerifyEmailPage(personal.verifyEmail, account)
                    FilmDoor(personal.film, pages)
                    LaunchedEffect(personal, pages) {
                        // Each page begins without what went wrong on the one before it, whichever way led there.
                        snapshotFlow { pages.lastOrNull() }.drop(1).collect {
                            personal.settings.forgetProblem()
                            appearance.forgetProblem()
                        }
                    }
                    left.SaveableStateProvider(SHELL) {
                        Shell(pages, personal, account.id, onOpenFilm = { if (Page.Film !in pages) pages.add(Page.Film) }) { page, place ->
                            // A page that is on its way out can still be pressed.
                            val turn = { change: () -> Unit -> if (pages.last() == page) change() }
                            PersonalPage(
                                page, place, personal, start, appearance, account, filmPicture,
                                onOpen = { next -> turn { pages.add(next) } },
                                onInstead = { next -> turn { pages[pages.lastIndex] = next } },
                                onBackTo = { next ->
                                    turn {
                                        pages.removeLastOrNull()
                                        if (pages.last() != next) pages.add(next)
                                    }
                                },
                                onSection = { kind, section ->
                                    turn {
                                        while (pages.size > 1) pages.removeLastOrNull()
                                        place.open(kind, section)
                                    }
                                },
                                onBack = { turn { pages.removeLastOrNull() } },
                            )
                        }
                    }
                }
            }
            // The next account begins at its library.
            if (account == null) {
                LaunchedEffect(Unit) {
                    while (pages.size > 1) pages.removeLastOrNull()
                    left.removeState(SHELL)
                    personalModels.forget()
                }
            }
        }
    }
}

private const val SHELL = "shell"

@Composable
private fun PersonalPage(
    page: Page,
    place: Place,
    personal: Personal,
    start: StartModel,
    appearance: AppearanceModel,
    account: Account,
    filmPicture: FilmPicture,
    onOpen: (Page) -> Unit,
    onInstead: (Page) -> Unit,
    onBackTo: (Page) -> Unit,
    onSection: (Kind, Section) -> Unit,
    onBack: () -> Unit,
) {
    val onAnotherServer = start::chooseServer
    val settings = personal.settings
    val ways = Ways(personal, page, onOpen)
    when (page) {
        Page.Home -> Inside { LibraryPage(place, ways, account, onAnotherServer) }
        is Page.Album -> Inside { AlbumPage(remember(page) { personal.album(page) }, ways, onBack) }
        is Page.Artist -> Inside { ArtistPage(remember(page) { personal.artist(page) }, ways, onBack) }
        is Page.Playlist -> Inside { PlaylistPage(remember(page) { personal.playlist(page) }, ways, onBack) }
        is Page.Genre -> Inside { GenrePage(remember(page) { personal.genre(page) }, page.name, ArtworkShape.Square, onBack) { AlbumCard(it, ways) } }
        is Page.Movie -> Inside { MoviePage(remember(page) { personal.movie(page) }, ways, onBack) }
        is Page.MovieGenre -> Inside { GenrePage(remember(page) { personal.movieGenre(page) }, page.name, ArtworkShape.Poster, onBack) { MovieCard(it, ways) } }
        is Page.Series -> Inside { SeriesPage(remember(page) { personal.series(page) }, ways, onBack) }
        is Page.Publication -> Inside { PublicationPage(remember(page) { personal.publication(page) }, ways, onBack) }
        is Page.Issue -> Inside { IssuePage(remember(page) { personal.issue(page) }, ways, onBack) }
        is Page.Audiobook -> Inside { AudiobookPage(remember(page) { personal.audiobook(page) }, ways, onBack) }
        is Page.Author -> Inside { BooksPage(remember(page) { personal.author(page) }, page.name, isSeries = false, ways, onBack) }
        is Page.BookSeries -> Inside { BooksPage(remember(page) { personal.bookSeries(page) }, page.name, isSeries = true, ways, onBack) }
        is Page.PodcastShow -> Inside { PodcastShowPage(remember(page) { personal.podcastShow(page) }, ways, onBack) }
        is Page.PodcastEpisode -> Inside { PodcastEpisodePage(remember(page) { personal.podcastEpisode(page) }, ways, onBack) }
        is Page.PageSearch -> Inside { PageSearchPage(page, remember(page) { personal.pageSearch(page) }, ways, onBack) }
        is Page.Reader -> ReaderPage(page, personal, onInstead, onBackTo, onBack)
        is Page.Book -> Inside { BookPage(remember(page) { personal.book(page) }, ways, onBack) }
        is Page.BookAuthor -> Inside { BooksOfPage(remember(page) { personal.booksOfAuthor(page) }, page.name, isSeries = false, ways, onBack) }
        is Page.SeriesOfBooks -> Inside { BooksOfPage(remember(page) { personal.booksOfSeries(page) }, page.name, isSeries = true, ways, onBack) }
        Page.BookAuthors -> Inside { BookAuthorsPage(ways, onBack) }
        Page.AllSeriesOfBooks -> Inside { BookSeriesPage(ways, onBack) }
        is Page.BookReader -> BookReaderPage(page, personal, onInstead, { onSection(Kind.Reading, Section.Books) }, onBack)
        Page.Countries -> Inside { CountriesPage(personal.library, ways, onBack) }
        Page.Notifications -> Inside { NotificationsPage(ways, onBack) }
        Page.NotificationKinds -> Inside { NotificationKindsPage(personal.notifications, onBack) }
        Page.Settings -> SettingsPage(settings, personal.notifications, appearance.look, start.session?.server.orEmpty(), onOpen, onAnotherServer, onBack)
        Page.QualityLimit -> QualityLimitPage(settings, onBack)
        Page.Equalizer -> EqualizerPage(settings, onAnotherServer, onBack)
        Page.WithoutEffect -> WithoutEffectPage(settings, onBack)
        Page.Appearance -> AppearancePage(appearance, appearance.look.moodShown(isSystemInDarkTheme()), onBack)
        Page.Devices -> DevicesPage(settings, onAnotherServer, onBack)
        Page.Film -> FilmPage(personal.film, ways, onBack, filmPicture)
    }
}

/** Clear of the clock and the edges of the screen. */
@Composable
private fun Inside(content: @Composable () -> Unit) = Box(Modifier.fillMaxSize().safeDrawingPadding()) { content() }
