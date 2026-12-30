package app.baander.library

import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.pluralStringResource
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.Shown
import app.baander.core.parametersOf
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.Card
import app.baander.design.CardGrid
import app.baander.design.ErrorState
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.Notice
import app.baander.design.SectionTitle
import app.baander.design.Shelf
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.design.shelfWidth
import app.baander.start.outdented

/** A shelf of the start page of music, and the section that has all of it. */
enum class HomeShelf(@param:StringRes val title: Int, val section: Section?) {
    RecentlyPlayed(R.string.shelf_recently_played, null),
    RecentlyAdded(R.string.shelf_recently_added, Section.Albums),
    Playlists(R.string.section_playlists, Section.Playlists),
    NotPlayed(R.string.shelf_not_played, null),
    Favorites(R.string.section_favorites, Section.Favorites);

    /** Several songs of an album were played as one album. */
    fun rowsOf(reading: Shown) = if (this == RecentlyPlayed) reading.rows.distinctBy { it.text("openId") } else reading.rows
}

/**
 * A start page: shelves under each other. One that has nothing leaves no gap, and one that cannot be read is named once
 * for all of them. [empty] says that all have nothing.
 */
@Composable
fun StartPage(readings: List<Shown>, empty: String = stringResource(R.string.home_empty), shelves: LazyListScope.() -> Unit) {
    Following(*readings.toTypedArray())
    val failed = readings.filter { it.reading.failure != null }
    val retry = { for (reading in failed) reading.retry() }
    val state = rememberLazyListState()
    val isWaiting = isWaiting(readings.any { it.reading.loading }) { state.firstVisibleItemIndex > 0 }
    when {
        !isWaiting && readings.any { it.rows.isNotEmpty() || it.value != null } -> Box(Modifier.fillMaxSize()) {
            LazyColumn(
                Modifier.fillMaxSize(),
                state,
                contentPadding = PaddingValues(top = 4.dp, bottom = Space.Xl),
                verticalArrangement = Arrangement.spacedBy(Space.Md),
            ) {
                failed.firstNotNullOfOrNull { it.reading.failure }?.let { problem ->
                    item("problem") {
                        Notice(
                            problem.message,
                            Modifier.padding(horizontal = BaanderTheme.pageMargin),
                            isError = true,
                            action = stringResource(R.string.try_again),
                            onAction = retry,
                        )
                    }
                }
                shelves()
            }
            ProblemOver(readings.firstNotNullOfOrNull { it.problem }) { readings.filter { it.problem != null }.forEach(Shown::retry) }
        }
        failed.isNotEmpty() -> Box(Modifier.fillMaxSize().padding(BaanderTheme.pageMargin), Alignment.Center) {
            ErrorState(failed.first().reading.failure?.message.orEmpty(), stringResource(R.string.try_again), retry)
        }
        readings.any { it.reading.loading } -> Skeleton(Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp))
        else -> Nothing(empty)
    }
}

/** A shelf of [rows], if there are any. */
fun LazyListScope.shelf(title: @Composable () -> String, key: String, rows: List<Item>, onOpen: (() -> Unit)? = null, card: @Composable (Item) -> Unit) {
    if (rows.isEmpty()) return
    item(key) { Shelf(title(), onOpen = onOpen) { items(rows) { card(it) } } }
}

@Composable
fun MusicHome(library: LibraryModel, ways: Ways, onSection: (Section) -> Unit) = StartPage(library.musicHome.map { it.second }) {
    for ((shelf, reading) in library.musicHome) {
        val open = shelf.section?.let { section -> { onSection(section) } }
        shelf({ stringResource(shelf.title) }, shelf.name, shelf.rowsOf(reading), open) { row ->
            val width = Modifier.width(ArtworkShape.Square.shelfWidth)
            when (shelf) {
                HomeShelf.RecentlyPlayed, HomeShelf.NotPlayed -> RecentCard(row, ways, width)
                HomeShelf.Playlists -> PlaylistCard(row, ways, width)
                else -> AlbumCard(row, ways, width)
            }
        }
    }
}

@Composable
fun AlbumCard(album: Item, ways: Ways, modifier: Modifier = Modifier) =
    Card(album.title, { ways.open(Page.Album(album.id)) }, modifier, album.text("artistName"), menu = { albumMenu(ways, album) }) { Cover(album.artworkUrl, album.title) }

@Composable
fun PlaylistCard(playlist: Item, ways: Ways, modifier: Modifier = Modifier) =
    Card(playlist.title, { ways.open(Page.Playlist(playlist.id)) }, modifier, playlist.text("songsText"), menu = { playlistMenu(ways, playlist) }) {
        Mosaic(playlist.texts("artworkUrls"), playlist.title)
    }

/** What was played belongs to an album, which is what a press leads to. */
val Item.isPlayedAlbum get() = text("openKind") == "album"

/** The album or movie of which something was played, or the song that belongs to no album, as a row of its own kind. */
fun itemOf(played: Item) = Item(
    parametersOf(
        "publicId" to played.text("openId"),
        "title" to if (played.isPlayedAlbum) played.text("albumTitle") else played.title,
        "artistName" to played.text("subtitle"),
        "gridLine" to played.text("subtitle"),
        "artworkUrl" to played.artworkUrl,
        "posterUrl" to played.artworkUrl,
    ),
)

@Composable
private fun RecentCard(played: Item, ways: Ways, modifier: Modifier) {
    val item = itemOf(played)
    if (played.isPlayedAlbum) return AlbumCard(item, ways, modifier)
    Card(item.title, { ways.music.play(Choice("song", item)) }, modifier, item.text("artistName"), menu = { songMenu(ways, item) }) {
        Cover(item.artworkUrl, item.title)
    }
}

@Composable
fun AlbumsSection(library: LibraryModel, ways: Ways) =
    LongCards(library.albums, ArtworkShape.Square, { Nothing(stringResource(R.string.albums_empty)) }) { AlbumCard(it, ways) }

@Composable
fun ArtistsSection(library: LibraryModel, ways: Ways) =
    LongRows(library.artists, { Nothing(stringResource(R.string.artists_empty)) }) { _, artist -> ArtistRow(artist, ways) }

@Composable
fun ArtistRow(artist: Item, ways: Ways) =
    ListRow(artist.title, { ways.open(Page.Artist(artist.id)) }, menu = { artistMenu(ways, artist) }, shape = ArtworkShape.Round) { Cover(artist.artworkUrl, artist.title) }

@Composable
fun AlbumRow(album: Item, ways: Ways) =
    ListRow(album.title, { ways.open(Page.Album(album.id)) }, subtitle = album.text("artistName"), menu = { albumMenu(ways, album) }) { Cover(album.artworkUrl, album.title) }

/** A song of a list that is no album. */
@Composable
fun SongRow(song: Item, ways: Ways, modifier: Modifier = Modifier, playlist: Item? = null, onPlay: () -> Unit) = ListRow(
    song.title,
    onPlay,
    modifier,
    subtitle = song.text("artistName").ifEmpty { song.text("albumName") },
    time = song.text("lengthText"),
    isPlaying = ways.personal.playing.isSong(song.id),
    menu = { songMenu(ways, song, playlist) },
) { Cover(song.artworkUrl, song.title) }

@Composable
fun SongsSection(library: LibraryModel, ways: Ways) {
    val name = stringResource(R.string.section_songs)
    LongRows(library.songs, { Nothing(stringResource(R.string.songs_empty)) }) { index, song ->
        SongRow(song, ways) { ways.music.playFrom(library.songs, index, "songs", name) }
    }
}

@Composable
fun PlaylistsSection(library: LibraryModel, ways: Ways) {
    Following(library.playlists)
    val reading = library.playlists.reading
    var isNaming by rememberSaveable { mutableStateOf(false) }
    Readable(library.playlists) {
        CardGrid(ArtworkShape.Square, Modifier.fillMaxSize()) {
            wide {
                Box { Button(stringResource(R.string.playlist_new), { isNaming = true }, icon = Lucide.Plus) }
            }
            if (reading.rows.isEmpty()) wide { Nothing(stringResource(R.string.playlists_empty)) }
            items(reading.rows.size, { reading.rows[it].id }) { PlaylistCard(reading.rows[it], ways) }
        }
    }
    if (isNaming) {
        NewPlaylist(ways.personal.picker, ways.personal.news) { created ->
            isNaming = false
            if (created != null) ways.open(Page.Playlist(created))
        }
    }
}

@Composable
fun GenresSection(library: LibraryModel, ways: Ways) {
    Following(library.genres)
    val reading = library.genres.reading
    Readable(library.genres) {
        if (reading.isEmpty) return@Readable Nothing(stringResource(R.string.genres_empty))
        LazyColumn(Modifier.fillMaxSize(), contentPadding = rowPadding) {
            items(reading.rows) { genre -> ListRow(genre.title, { ways.open(Page.Genre(genre.text("slug"), genre.title)) }) }
        }
    }
}

/** Albums and artists on a shelf each, and all songs below them. */
@Composable
fun FavoritesSection(library: LibraryModel, ways: Ways) {
    val albums = library.favoriteAlbums
    val artists = library.favoriteArtists
    val songs = library.favoriteSongs
    Following(albums, artists)
    Readable(albums, artists) {
        val name = stringResource(R.string.favorite_songs)
        val hasShelves = albums.rows.isNotEmpty() || artists.rows.isNotEmpty()
        val head = @Composable {
            FavoriteShelf(R.string.section_albums, albums.rows) { AlbumCard(it, ways, Modifier.width(ArtworkShape.Square.shelfWidth)) }
            FavoriteShelf(R.string.section_artists, artists.rows) { ArtistCard(it, ways) }
            if ((songs.total ?: 0) > 0) SectionTitle(stringResource(R.string.section_songs), Modifier.padding(horizontal = Space.Sm))
        }
        LongRows(songs, { Nothing(stringResource(R.string.favorites_empty)) }, head = head.takeIf { hasShelves }) { index, song ->
            SongRow(song, ways) { ways.music.playFrom(songs, index, "favorites", name) }
        }
    }
}

@Composable
private fun FavoriteShelf(@StringRes title: Int, rows: List<Item>, card: @Composable (Item) -> Unit) {
    if (rows.isEmpty()) return
    // The rows of the page begin outside its margin, and a shelf reaches from edge to edge.
    Shelf(stringResource(title), Modifier.outdented(BaanderTheme.pageMargin - Space.Sm).padding(bottom = Space.Md)) { items(rows) { card(it) } }
}

@Composable
private fun ArtistCard(artist: Item, ways: Ways) =
    Card(artist.title, { ways.open(Page.Artist(artist.id)) }, Modifier.width(ArtworkShape.Square.shelfWidth), menu = { artistMenu(ways, artist) }) {
        Cover(artist.artworkUrl, artist.title)
    }

/** The number of songs of an artist or an album as a person reads it. */
@Composable
fun albumsText(count: Int): String = pluralStringResource(R.plurals.albums, count, count)
