package app.baander.library

import app.baander.core.ClientCore
import app.baander.core.LongList
import app.baander.core.PartsBy
import app.baander.core.Problem
import app.baander.core.Reading
import app.baander.core.Shown
import app.baander.core.shown
import app.baander.core.watch
import kotlinx.serialization.json.JsonArray

/**
 * What the library of an account has to show. Each list is read when its section opens, and stays for the way back. A TV is
 * a device that [isShared].
 */
class LibraryModel(private val core: ClientCore, private val viewer: String, private val isShared: Boolean = false) {
    val types = Shown(core.watch("library.mediaTypes", "filled" to true, "reading" to true), isWhole = { it.value?.json?.get("filled") is JsonArray })
    val libraries = core.shown("library.libraries")

    /** What stands along the lower edge or in the sidebar. Null until the core knows what the account can see. */
    val kinds: List<Kind>?
        get() {
            if (!types.isWhole(types.reading)) return null
            val filled = types.value?.texts("filled").orEmpty()
            return Kind.entries.filter { (it.key == null || it.key in filled) && (it.isOnTv || !isShared) }
        }

    /** Whether there are magazines, newspapers or comics to read, and whether there are books. */
    val hasIssues get() = types.value?.item("reading")?.isTrue("issues") != false
    val hasBooks get() = types.value?.item("reading")?.isTrue("books") == true

    /** The sections of a [kind] without those that the account can see no library for. */
    fun sectionsOf(kind: Kind): List<Section> = kind.sections.filter {
        when (it) {
            Section.AllTitles -> hasIssues
            Section.Books -> hasBooks
            else -> true
        }
    }

    val problem: Problem? get() = libraries.reading.failure

    /** The core reads the libraries once for each of the two. */
    fun retry() {
        types.retry()
        libraries.retry()
    }

    val musicHome by lazy {
        listOf(
            HomeShelf.RecentlyPlayed to core.shown("activity.recent", "mediaType" to "music", "limit" to SHELF),
            HomeShelf.RecentlyAdded to core.shown("library.albums", "sort" to "added", "order" to "desc", "limit" to SHELF),
            HomeShelf.Playlists to core.shown("library.playlists", "viewer" to viewer, "limit" to SHELF),
            HomeShelf.NotPlayed to core.shown("activity.notPlayed"),
            HomeShelf.Favorites to core.shown("favorites.albums", "limit" to SHELF),
        )
    }
    val albums by lazy { LongList(core, "library.albums", "sort" to "title", "order" to "asc") }
    val artists by lazy { LongList(core, "library.artists", "sort" to "name", "order" to "asc") }
    val songs by lazy { LongList(core, "library.songs", "sort" to "title", "order" to "asc", by = PartsBy.Cursor) }
    val playlists by lazy { core.shown("library.playlists", "viewer" to viewer, "all" to true) }
    val genres by lazy { core.shown("library.genres") }
    val favoriteAlbums by lazy { core.shown("favorites.albums", "limit" to 48) }
    val favoriteArtists by lazy { core.shown("favorites.artists", "limit" to 48) }
    val favoriteSongs by lazy { LongList(core, "favorites.songs", size = 48) }

    val begunMovies by lazy { core.shown("viewing.continueWatching", "kind" to "movie") }
    val discovery by lazy { core.shown("movies.discovery") }

    /** The two that have the most movies. */
    val topMovieGenres get() = discovery.value?.items("genres").orEmpty().sortedByDescending { it.number("count") }.take(2)
    val movies by lazy { LongList(core, "movies.list", "sort" to "title_asc", size = 48) }
    val movieGenres by lazy { core.shown("movies.allGenres") }
    val favoriteMovies by lazy { LongList(core, "favorites.movies", size = 48) }

    /** The server leaves these series out of those that go on with their next episode. */
    val begunEpisodes by lazy { core.shown("viewing.continueWatching", "kind" to "episode") }
    val upNext by lazy { core.shown("viewing.upNext") }
    val someShows by lazy { core.shown("series.list", "limit" to SHELF) }
    val shows by lazy { LongList(core, "series.list", size = 48) }

    val starred by lazy { core.shown("radio.starredStations") }
    val countries by lazy { core.shown("radio.countries") }

    private val stations = mutableMapOf<String, LongList>()

    fun stationsOf(country: String): LongList =
        stations.getOrPut(country) { LongList(core, "radio.stations", "country" to country) }

    private val genreShelves = mutableMapOf<String, Shown>()

    /** Some movies of a genre, the newest first. */
    fun moviesOf(genre: String) = genreShelves.getOrPut(genre) { core.shown("movies.list", "genre" to genre, "sort" to "added_desc", "limit" to SHELF) }

    private companion object {
        /** As many as somebody looks through sideways. */
        const val SHELF = 20
    }
}

val Reading.isEmpty get() = isAnswered && rows.isEmpty()
