package app.baander.tv

import androidx.activity.compose.BackHandler
import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.remember
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.navigation3.runtime.NavBackStack
import androidx.navigation3.runtime.NavKey
import androidx.navigation3.runtime.rememberNavBackStack
import app.baander.Page
import app.baander.PageStack
import app.baander.Personal
import app.baander.R
import app.baander.core.Following
import app.baander.core.News
import app.baander.design.Lucide
import app.baander.design.Notice
import app.baander.design.Tv
import app.baander.design.TvRail
import app.baander.library.Kind
import app.baander.library.LocalCovers
import app.baander.library.Section
import app.baander.library.Ways
import kotlinx.coroutines.delay
import kotlinx.serialization.Serializable

/** A place in the rail. */
enum class Entry(@param:StringRes val title: Int, val kind: Kind? = null) {
    Music(R.string.kind_music, Kind.Music),
    Movies(R.string.kind_movies, Kind.Movies),
    Tv(R.string.kind_tv, Kind.Tv),
    Radio(R.string.kind_radio, Kind.Radio),
    Search(R.string.kind_search, Kind.Search),
    NowPlaying(R.string.tv_now_playing),
    Who(R.string.tv_who),
    Settings(R.string.settings),
}

/** The page under every other one. Without an [entry] nobody has chosen one yet, and the first kind of media is open. */
@Serializable
data class Start(val entry: Entry? = null) : NavKey

/** A whole section of the library, such as all albums. */
@Serializable
data class All(val kind: Kind, val section: Section) : NavKey

/** Where the member who uses the TV sets or changes their PIN. */
@Serializable
data object NewPin : NavKey

/**
 * The pages of the member who uses the TV, beside the rail. Somebody who comes [fromPicker] is where they went there from.
 * What becomes of a send or of a film [moves] them.
 */
@Composable
fun TvShell(household: HouseholdModel, member: Member, personal: Personal, top: TopPage, fromPicker: Boolean, moves: @Composable (NavBackStack<NavKey>) -> Unit) {
    val library = personal.library
    Following(library.types, library.libraries)
    val pages = rememberNavBackStack(Start())
    LaunchedEffect(personal, pages) { snapshotFlow { pages.toList() }.collect(personal::keepOnly) }
    moves(pages)
    val kinds = library.kinds
    if (kinds == null && library.problem == null) return
    val entries = Entry.entries.filter { it.kind == null || it.kind in kinds.orEmpty() }
    val open = (pages.first() as Start).entry?.takeIf { it in entries } ?: entries.first()
    val places = remember { List(Entry.entries.size) { FocusRequester() } }
    if (fromPicker) {
        LaunchedEffect(Unit) {
            top.focus?.yield()
            places[entries.indexOf(Entry.Who)].requestFocus()
        }
    }
    val toRail: () -> Unit = { places[entries.indexOf(open)].requestFocus() }
    BackHandler(!top.isRailFocused && pages.size == 1, toRail)
    DisposableEffect(Unit) { onDispose { top.isRailFocused = false } }

    CompositionLocalProvider(LocalCovers provides personal.covers) {
        Box(Modifier.fillMaxSize()) {
            Row(Modifier.fillMaxSize().padding(start = Tv.SafeAreaHorizontal, end = Tv.SafeAreaHorizontal - PageSides)) {
                TvRail(
                    entries.map { stringResource(it.title) },
                    entries.indexOf(open),
                    { index -> if (entries[index] == Entry.Who) household.openPicker() else pages.begin(entries[index]) },
                    Modifier.padding(vertical = Tv.SafeAreaVertical).onFocusChanged { top.isRailFocused = it.hasFocus },
                    places.take(entries.size),
                )
                Spacer(Modifier.width(24.dp - PageSides))
                Box(Modifier.weight(1f)) {
                    PageStack(pages, { pages.removeLastOrNull() }) { page ->
                        FocusedPage(page == pages.lastOrNull(), top, Modifier.fillMaxSize(), toRail) {
                            // A page that was left can still be pressed, or hear an answer.
                            val turn = { change: () -> Unit -> if (pages.last() == page) change() }
                            val ways = remember(personal) { Ways(personal) { next -> turn { pages.add(next) } } }
                            TvPage(page, open, TvWays(ways) { next -> turn { pages.add(next) } }, household, member, { turn { pages.removeLastOrNull() } })
                        }
                    }
                }
            }
            Told(personal.news, Modifier.align(Alignment.BottomCenter).padding(bottom = Tv.SafeAreaVertical).width(480.dp))
        }
    }
}

/** How far a page reaches over its content, so that the ring of a focused element has room. */
val PageSides = 16.dp

internal fun NavBackStack<NavKey>.begin(entry: Entry) {
    this[0] = Start(entry)
    while (size > 1) removeLastOrNull()
}

/** The ways from a page of the TV: those of every device, and to a page that only a TV has. */
class TvWays(val shared: Ways, val open: (NavKey) -> Unit) {
    val personal get() = shared.personal
    val music get() = shared.music
    val viewing get() = shared.viewing
    val library get() = shared.personal.library
}

@Composable
private fun TvPage(page: NavKey, open: Entry, ways: TvWays, household: HouseholdModel, member: Member, onBack: () -> Unit) {
    val personal = ways.personal
    when (page) {
        is Start -> StartOf(open, page.entry == null, ways, household, member)
        is All -> AllOf(page, ways)
        NewPin -> NewPinPage(household, member, onBack)
        is Page.Album -> AlbumPage(remember(page) { personal.album(page) }, ways)
        is Page.Artist -> ArtistPage(remember(page) { personal.artist(page) }, ways)
        is Page.Playlist -> PlaylistPage(remember(page) { personal.playlist(page) }, ways)
        is Page.Genre -> AlbumsOfGenre(remember(page) { personal.genre(page) }, page.name, ways)
        is Page.Movie -> MoviePage(remember(page) { personal.movie(page) }, ways, household)
        is Page.MovieGenre -> MoviesOfGenre(remember(page) { personal.movieGenre(page) }, page.name, ways)
        is Page.Series -> SeriesPage(remember(page) { personal.series(page) }, ways, household)
        Page.Countries -> CountriesPage(ways)
    }
}

@Composable
private fun StartOf(entry: Entry, isUnchosen: Boolean, ways: TvWays, household: HouseholdModel, member: Member) {
    val library = ways.library
    val problem = library.problem.takeIf { library.kinds == null }
    when {
        // The settings, the search and what plays are there without the library.
        problem != null && (isUnchosen || entry.kind != null) -> TroublePage(problem.message, library::retry, household::chooseServer)
        // Radio is there without a library, and says nothing of why the rest is missing.
        isUnchosen && library.kinds.orEmpty().none { it.key != null } -> NoLibraryPage(library::retry)
        else -> when (entry) {
            Entry.Music -> MusicStart(ways)
            Entry.Movies -> MoviesStart(ways)
            Entry.Tv -> SeriesStart(ways)
            Entry.Radio -> RadioStart(ways)
            Entry.Search -> SearchPage(ways)
            Entry.NowPlaying -> NowPlayingPage(ways.personal.playing, ways.shared)
            Entry.Who -> Unit
            Entry.Settings -> SettingsPage(ways, household, member)
        }
    }
}

/** The newest message, for as long as a person needs to read it. */
@Composable
internal fun Told(news: News, modifier: Modifier) {
    val message = news.current ?: return
    LaunchedEffect(message) {
        delay(4_000)
        news.dismiss(message)
    }
    Notice(message.text, modifier, icon = if (message.isError) Lucide.TriangleAlert else Lucide.Check, isError = message.isError)
}
