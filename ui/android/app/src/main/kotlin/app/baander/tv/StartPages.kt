package app.baander.tv

import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import app.baander.Page
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.Shown
import app.baander.design.ArtworkShape
import app.baander.design.ListRow
import app.baander.design.SectionTitle
import app.baander.design.Shelf
import app.baander.design.StationTile
import app.baander.design.Tv
import app.baander.design.TvTile
import app.baander.library.Choice
import app.baander.library.Cover
import app.baander.library.HomeShelf
import app.baander.library.Kind
import app.baander.library.Mosaic
import app.baander.library.Section
import app.baander.library.UpperPart
import app.baander.library.albumMenu
import app.baander.library.artistMenu
import app.baander.library.begunMenu
import app.baander.library.itemOf
import app.baander.library.movieMenu
import app.baander.library.playlistMenu
import app.baander.library.seriesMenu
import app.baander.library.songMenu
import app.baander.library.stationMenu
import app.baander.start.outdented

// The tiles. Holding OK opens the menu of an item.

@Composable
fun AlbumTile(album: Item, ways: TvWays, modifier: Modifier) =
    TvTile(album.title, { ways.open(Page.Album(album.id)) }, modifier, album.text("artistName"), menu = { albumMenu(ways.shared, album) }) { Cover(album.artworkUrl, album.title) }

@Composable
fun ArtistTile(artist: Item, ways: TvWays, modifier: Modifier) =
    TvTile(artist.title, { ways.open(Page.Artist(artist.id)) }, modifier, menu = { artistMenu(ways.shared, artist) }) { Cover(artist.artworkUrl, artist.title) }

@Composable
fun PlaylistTile(playlist: Item, ways: TvWays, modifier: Modifier) =
    TvTile(playlist.title, { ways.open(Page.Playlist(playlist.id)) }, modifier, playlist.text("songsText"), menu = { playlistMenu(ways.shared, playlist) }) {
        Mosaic(playlist.texts("artworkUrls"), playlist.title)
    }

@Composable
fun SongTile(song: Item, ways: TvWays, modifier: Modifier, onPlay: () -> Unit = { ways.music.play(Choice("song", song)) }) =
    TvTile(song.title, onPlay, modifier, song.text("artistName"), menu = { songMenu(ways.shared, song) }) { Cover(song.artworkUrl, song.title) }

@Composable
fun MovieTile(movie: Item, ways: TvWays, modifier: Modifier) =
    TvTile(movie.title, { ways.open(Page.Movie(movie.id)) }, modifier, movie.text("year"), ArtworkShape.Poster, { movieMenu(ways.shared, movie) }) { Cover(movie.text("posterUrl"), movie.title) }

@Composable
fun SeriesTile(series: Item, ways: TvWays, modifier: Modifier) =
    TvTile(series.title, { ways.open(Page.Series(series.id)) }, modifier, series.text("seasonCountText"), ArtworkShape.Poster, { seriesMenu(ways.shared, series) }) {
        Cover(series.text("posterUrl"), series.title)
    }

@Composable
fun StationOf(station: Item, ways: TvWays, isStarred: Boolean, modifier: Modifier) =
    StationTile(station.title, { ways.music.playStation(station) }, modifier, station.text("placeText"), ways.personal.playing.isStation(station.id)) {
        stationMenu(ways.shared, station, isStarred)
    }

/** A film or an episode that somebody has begun, or the one that follows. A press goes on with it. */
@Composable
private fun BegunTile(begun: Item, ways: TvWays, modifier: Modifier) {
    val series = begun.text("seriesTitle")
    val line = if (series.isEmpty()) begun.text("resumeLine") else "${begun.text("label")} · ${begun.title}"
    val picture: @Composable BoxScope.() -> Unit = { Cover(begun.text("posterUrl"), begun.title, UpperPart) }
    TvTile(series.ifEmpty { begun.title }, { ways.viewing.goOn(begun) }, modifier, line.ifEmpty { null }, ArtworkShape.Wide, { begunMenu(ways.shared, begun) }, picture)
}

// The start pages

@Composable
private fun TvWays.toSections(kind: Kind): List<Pair<String, () -> Unit>> =
    kind.sections.drop(1).map { section -> stringResource(section.title) to { open(All(kind, section)) } }

@Composable
fun MusicStart(ways: TvWays) {
    val home = ways.library.musicHome
    RowsPage(stringResource(R.string.kind_music), ways.toSections(Kind.Music), home.map { it.second }, stringResource(R.string.home_empty)) {
        for ((shelf, reading) in home) {
            // Several songs of an album are one album here.
            val rows = if (shelf == HomeShelf.RecentlyPlayed) reading.rows.distinctBy { it.text("openId") } else reading.rows
            row(shelf.name, rows, { stringResource(shelf.title) }) { item, place ->
                when (shelf) {
                    HomeShelf.RecentlyPlayed, HomeShelf.NotPlayed ->
                        if (item.text("openKind") == "album") AlbumTile(itemOf(item), ways, place) else SongTile(itemOf(item), ways, place)
                    HomeShelf.Playlists -> PlaylistTile(item, ways, place)
                    else -> AlbumTile(item, ways, place)
                }
            }
        }
    }
}

@Composable
fun MoviesStart(ways: TvWays) {
    val library = ways.library
    val added = library.discovery.value?.items("recentlyAdded").orEmpty()
    // Those that have the most.
    val genres = library.discovery.value?.items("genres").orEmpty().sortedByDescending { it.number("count") }.take(2)
    val shelves = genres.map { it to library.moviesOf(it.text("slug")) }
    RowsPage(
        stringResource(R.string.kind_movies),
        ways.toSections(Kind.Movies),
        listOf(library.begunMovies, library.discovery) + shelves.map { it.second },
        stringResource(R.string.movies_empty),
        hasSome = library.begunMovies.rows.isNotEmpty() || added.isNotEmpty(),
    ) {
        row("begun", library.begunMovies.rows, { stringResource(R.string.shelf_continue) }) { item, place -> BegunTile(item, ways, place) }
        row("added", added, { stringResource(R.string.shelf_recently_added) }) { item, place -> MovieTile(item, ways, place) }
        for ((genre, movies) in shelves) {
            row("genre ${genre.text("slug")}", movies.rows, { genre.title }) { item, place -> MovieTile(item, ways, place) }
        }
    }
}

@Composable
fun SeriesStart(ways: TvWays) {
    val library = ways.library
    RowsPage(stringResource(R.string.kind_tv), ways.toSections(Kind.Tv), listOf(library.upNext, library.someShows), stringResource(R.string.shows_empty)) {
        row("next", library.upNext.rows, { stringResource(R.string.shelf_up_next) }) { item, place -> BegunTile(item, ways, place) }
        row("shows", library.someShows.rows, { stringResource(R.string.section_shows) }) { item, place -> SeriesTile(item, ways, place) }
    }
}

/** The starred stations, and those of each country that the member has chosen. */
@Composable
fun RadioStart(ways: TvWays) {
    val library = ways.library
    val chosen = library.countries.rows.filter { it.isTrue("subscribed") }
    val starred = library.starred.rows
    val countries = stringResource(R.string.countries) to { ways.open(Page.Countries) }
    val awaited = library.countries.value?.texts("awaited").orEmpty()
    RowsPage(
        stringResource(R.string.kind_radio), listOf(countries), listOf(library.starred, library.countries), stringResource(R.string.stations_none),
        hasSome = starred.isNotEmpty() || library.countries.reading.isAnswered,
    ) {
        row("starred", starred, { stringResource(R.string.section_starred) }) { item, place -> StationOf(item, ways, true, place) }
        for (country in chosen) {
            val code = country.text("code")
            item("country $code") {
                val list = library.stationsOf(code)
                LongRow(list, country.title, code) { item, place -> StationOf(item, ways, starred.any { it.id == item.id }, place) }
                if (list.total == 0) {
                    val text = if (code in awaited) R.string.stations_awaited else R.string.stations_empty
                    Quiet(stringResource(text, country.title), Modifier.padding(horizontal = PageSides))
                }
            }
        }
        if (chosen.isEmpty() && starred.isEmpty()) {
            item("none") { Quiet(stringResource(R.string.stations_none), Modifier.padding(PageSides, Tv.SafeAreaVertical)) }
        }
    }
}

// Whole sections

@Composable
fun AllOf(page: All, ways: TvWays) {
    val library = ways.library
    val title = stringResource(page.section.title)
    val head = @Composable { PageHead(title) }
    when (page.section) {
        Section.Albums -> Grid(library.albums, ArtworkShape.Square, stringResource(R.string.albums_empty), head) { item, place -> AlbumTile(item, ways, place) }
        Section.Artists -> Grid(library.artists, ArtworkShape.Square, stringResource(R.string.artists_empty), head) { item, place -> ArtistTile(item, ways, place) }
        Section.Songs -> LongRows(library.songs, stringResource(R.string.songs_empty), head = head) { index, song, place ->
            SongRow(song, ways, place) { playFrom(library.songs, index, "songs", title, ways) }
        }
        Section.Playlists -> WholeGrid(library.playlists, stringResource(R.string.playlists_empty), head) { item, place -> PlaylistTile(item, ways, place) }
        Section.AllMovies -> Grid(library.movies, ArtworkShape.Poster, stringResource(R.string.movies_empty), head) { item, place -> MovieTile(item, ways, place) }
        Section.Shows -> Grid(library.shows, ArtworkShape.Poster, stringResource(R.string.shows_empty), head) { item, place -> SeriesTile(item, ways, place) }
        Section.Genres -> if (page.kind == Kind.Movies) {
            Names(library.movieGenres, title, { it.text("countText") }) { ways.open(Page.MovieGenre(it.text("slug"), it.title)) }
        } else {
            Names(library.genres, title, { "" }) { ways.open(Page.Genre(it.text("slug"), it.title)) }
        }
        Section.Favorites -> if (page.kind == Kind.Movies) {
            Grid(library.favoriteMovies, ArtworkShape.Poster, stringResource(R.string.favorite_movies_empty), head) { item, place -> MovieTile(item, ways, place) }
        } else {
            FavoriteMusic(ways)
        }
        Section.Home, Section.Starred, Section.Stations -> Unit
    }
}

/** Albums and artists in a row each, and all songs below them. */
@Composable
private fun FavoriteMusic(ways: TvWays) {
    val library = ways.library
    val songs = library.favoriteSongs
    val name = stringResource(R.string.favorite_songs)
    Following(library.favoriteAlbums, library.favoriteArtists)
    val hasRows = library.favoriteAlbums.rows.isNotEmpty() || library.favoriteArtists.rows.isNotEmpty()
    val head = @Composable {
        PageHead(stringResource(R.string.section_favorites))
        FavoriteRow("albums", R.string.section_albums, library.favoriteAlbums) { item, place -> AlbumTile(item, ways, place) }
        FavoriteRow("artists", R.string.section_artists, library.favoriteArtists) { item, place -> ArtistTile(item, ways, place) }
        if (hasRows && (songs.total ?: 0) > 0) SectionTitle(stringResource(R.string.section_songs))
    }
    LongRows(songs, if (hasRows) "" else stringResource(R.string.favorites_empty), head = head) { index, song, place ->
        SongRow(song, ways, place) { playFrom(songs, index, "favorites", name, ways) }
    }
}

@Composable
private fun FavoriteRow(key: String, @StringRes title: Int, shown: Shown, tile: @Composable (Item, Modifier) -> Unit) {
    if (shown.rows.isEmpty()) return
    // A row of tiles reaches from edge to edge of the page.
    Shelf(stringResource(title), Modifier.outdented(PageSides)) { items(shown.rows) { tile(it, Modifier.spot("$key ${it.id}")) } }
}

fun playFrom(list: LongList, index: Int, source: String, name: String, ways: TvWays) {
    val (place, songs) = list.around(index)
    ways.music.play(Choice(songs, source, name), place)
}

/** A song of a list that is no album. */
@Composable
fun SongRow(song: Item, ways: TvWays, modifier: Modifier, onPlay: () -> Unit) = ListRow(
    song.title,
    onPlay,
    modifier,
    subtitle = song.text("artistName").ifEmpty { song.text("albumName") },
    time = song.text("lengthText"),
    isPlaying = ways.personal.playing.isSong(song.id),
    menu = { songMenu(ways.shared, song) },
) { Cover(song.artworkUrl, song.title) }

/** The names of genres, each of which leads to a page of its own. */
@Composable
private fun Names(shown: Shown, title: String, detail: (Item) -> String, onOpen: (Item) -> Unit) {
    Following(shown)
    Readable(shown.reading.isAnswered, shown.reading.failure, shown::retry) {
        LazyColumn(Modifier.fillMaxSize(), contentPadding = RowSpace) {
            item("head") { Box(Modifier.padding(horizontal = RowSides)) { PageHead(title) } }
            if (shown.rows.isEmpty()) item("empty") { Quiet(stringResource(R.string.genres_empty), Modifier.padding(horizontal = RowSides)) }
            itemsIndexed(shown.rows) { index, item -> ListRow(item.title, { onOpen(item) }, Modifier.spot("row $index"), subtitle = detail(item)) }
        }
    }
}
