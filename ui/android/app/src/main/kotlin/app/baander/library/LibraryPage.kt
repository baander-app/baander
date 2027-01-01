package app.baander.library

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.saveable.rememberSaveableStateHolder
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.books.BooksSection
import app.baander.core.Account
import app.baander.core.Problem
import app.baander.design.BaanderTheme
import app.baander.design.ErrorState
import app.baander.design.Form
import app.baander.design.PageHead
import app.baander.design.PersonButton
import app.baander.design.Skeleton
import app.baander.design.Tabs
import app.baander.listening.AllAudiobooks
import app.baander.listening.AllShows
import app.baander.listening.AudiobooksHome
import app.baander.listening.AuthorsSection
import app.baander.listening.BookSeriesSection
import app.baander.listening.PodcastsHome
import app.baander.listening.Subscribable
import app.baander.listening.SubscribeButton
import app.baander.reading.BookmarksSection
import app.baander.reading.ReadingHome
import app.baander.reading.TitlesSection
import app.baander.search.SearchPage
import app.baander.start.ObstaclePage
import app.baander.start.PageAction

/** The page under every other one: the section of the [place] where a person is. */
@Composable
fun LibraryPage(place: Place, ways: Ways, account: Account, onAnotherServer: () -> Unit) {
    val library = ways.personal.library
    val onSettings = { ways.open(Page.Settings) }
    val kinds = library.kinds ?: return UnknownLibrary(library.problem, library::retry, account, onSettings, onAnotherServer)
    val kind = place.kindAmong(kinds) ?: return NoLibraryPage(library::retry, onSettings)
    val offered = library.sectionsOf(kind)
    val section = place.sectionAmong(offered, kind)
    val sections = rememberSaveableStateHolder()
    val page = @Composable { onSubscribe: (() -> Unit)? ->
        Column(Modifier.fillMaxSize()) {
            // A large text leaves no room for it beside the title. It then scrolls with the page.
            val isInHead = !BaanderTheme.hasLargeText
            if (section != null) {
                // The sidebar of a tablet has the sections and the way to the settings.
                val isTablet = BaanderTheme.form == Form.Tablet
                Head(stringResource(if (isTablet && section != Section.Home) section.title else kind.title), account, onSettings) {
                    if (onSubscribe != null && isInHead) SubscribeButton(onSubscribe)
                }
                if (!isTablet) {
                    Tabs(offered.map { stringResource(it.title) }, offered.indexOf(section), { place.open(kind, offered[it]) })
                }
            }
            // Each section keeps the place that a person has scrolled to.
            sections.SaveableStateProvider("$kind $section") {
                SectionContent(kind, section, library, ways, { place.open(kind, it) }, onSubscribe.takeUnless { isInHead })
            }
        }
    }
    if (kind == Kind.Podcasts) Subscribable(ways, page) else page(null)
}

@Composable
private fun SectionContent(
    kind: Kind, section: Section?, library: LibraryModel, ways: Ways, onSection: (Section) -> Unit, onSubscribe: (() -> Unit)?,
) = when (kind) {
    Kind.Music -> when (section) {
        Section.Albums -> AlbumsSection(library, ways)
        Section.Artists -> ArtistsSection(library, ways)
        Section.Songs -> SongsSection(library, ways)
        Section.Playlists -> PlaylistsSection(library, ways)
        Section.Genres -> GenresSection(library, ways)
        Section.Favorites -> FavoritesSection(library, ways)
        else -> MusicHome(library, ways, onSection)
    }
    Kind.Movies -> when (section) {
        Section.AllMovies -> MoviesSection(library, ways)
        Section.Genres -> MovieGenresSection(library, ways)
        Section.Favorites -> FavoriteMoviesSection(library, ways)
        else -> MoviesHome(library, ways, onSection)
    }
    Kind.Tv -> if (section == Section.Shows) ShowsSection(library, ways) else TvHome(library, ways, onSection)
    Kind.Radio -> if (section == Section.Stations) StationsSection(library, ways) else StarredSection(library, ways, onSection)
    Kind.Podcasts -> if (section == Section.AllShows) AllShows(ways, onSubscribe) else PodcastsHome(ways, onSection, onSubscribe)
    Kind.Audiobooks -> when (section) {
        Section.AllAudiobooks -> AllAudiobooks(ways)
        Section.Authors -> AuthorsSection(ways)
        Section.BookSeries -> BookSeriesSection(ways)
        else -> AudiobooksHome(ways, onSection)
    }
    Kind.Reading -> when (section) {
        Section.AllTitles -> TitlesSection(ways)
        Section.Books -> BooksSection(ways)
        Section.Bookmarks -> BookmarksSection(ways)
        else -> ReadingHome(ways, onSection)
    }
    Kind.Search -> SearchPage(ways.personal.search, ways)
}

@Composable
private fun Head(title: String, account: Account, onSettings: () -> Unit, button: @Composable () -> Unit = {}) = PageHead(title) {
    button()
    if (BaanderTheme.form != Form.Tablet) PersonButton(account.name, stringResource(R.string.settings), onSettings)
}

/** What the account can see is not known yet, or cannot be read. */
@Composable
private fun UnknownLibrary(problem: Problem?, onRetry: () -> Unit, account: Account, onSettings: () -> Unit, onAnotherServer: () -> Unit) {
    Column(Modifier.fillMaxSize()) {
        Head(if (problem == null) "" else stringResource(R.string.kind_music), account, onSettings)
        if (problem == null) return@Column Skeleton(Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp))
        Box(Modifier.fillMaxSize(), Alignment.Center) {
            ErrorState(
                problem.message,
                stringResource(R.string.try_again),
                onRetry,
                otherAction = stringResource(R.string.another_server),
                onOtherAction = onAnotherServer,
            )
        }
    }
}

@Composable
private fun NoLibraryPage(onCheck: () -> Unit, onSettings: () -> Unit) =
    ObstaclePage(stringResource(R.string.no_library_title), stringResource(R.string.no_library_text)) {
        PageAction(stringResource(R.string.no_library_check), onCheck)
        PageAction(stringResource(R.string.settings), onSettings, isPrimary = false)
    }
