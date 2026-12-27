package app.baander.library

import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.produceState
import androidx.compose.ui.res.stringResource
import app.baander.Page
import app.baander.Personal
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.Item
import app.baander.core.parametersOf
import app.baander.design.Lucide
import app.baander.design.MenuItem
import app.baander.playing.Start
import kotlinx.serialization.json.JsonObject

/** Where a page leads, and what it can do for the account it belongs to. They begin at the page [from]. */
class Ways(val personal: Personal, private val from: Page? = null, val open: (Page) -> Unit) {
    val music get() = personal.music
    val viewing get() = personal.viewing

    /** An entry of a menu that leads to the [page], unless the menu is on that page. */
    @Composable
    fun entry(@StringRes title: Int, page: Page): MenuItem? = MenuItem(stringResource(title)) { open(page) }.takeIf { page != from }
}

/** The page of an album's artist, once it is known which artist that is. */
@Composable
fun artistOf(ways: Ways, album: Item): Page.Artist? = produceState<Page.Artist?>(null, album.id) {
    value = try {
        ways.music.artistOf(album)?.let { Page.Artist(it) }
    } catch (_: ClientFailure) {
        null
    }
}.value

@Composable
fun songMenu(ways: Ways, song: Item, playlist: Item? = null): List<MenuItem> = listOfNotNull(
    *queueing(ways, Choice("song", song)),
    addToPlaylist(ways, "song", song),
    playOn(ways, song.title) { ways.music.tracksOf(Choice("song", song)).json },
    favorite(ways, "song", song.id),
    song.text("albumId").takeIf { it.isNotEmpty() }?.let { ways.entry(R.string.menu_album, Page.Album(it)) },
    playlist?.let {
        MenuItem(stringResource(R.string.menu_remove_song), isDestructive = true) { ways.music.removeFromPlaylist(it, song) }
    },
)

@Composable
fun albumMenu(ways: Ways, album: Item): List<MenuItem> = listOfNotNull(
    *queueing(ways, Choice("album", album)),
    addToPlaylist(ways, "album", album),
    playOn(ways, album.title) { ways.music.tracksOf(Choice("album", album)).json },
    favorite(ways, "album", album.id),
    artistOf(ways, album)?.let { ways.entry(R.string.menu_artist, it) },
)

@Composable
fun artistMenu(ways: Ways, artist: Item): List<MenuItem> = listOfNotNull(
    MenuItem(stringResource(R.string.play), Lucide.Play) { ways.music.play(Choice("artist", artist)) },
    MenuItem(stringResource(R.string.shuffle), Lucide.Shuffle) { ways.music.play(Choice("artist", artist), shuffle = true) },
    playOn(ways, artist.title) { ways.music.tracksOf(Choice("artist", artist)).json },
    favorite(ways, "artist", artist.id),
)

@Composable
fun playlistMenu(ways: Ways, playlist: Item): List<MenuItem> = listOfNotNull(
    MenuItem(stringResource(R.string.play), Lucide.Play) { ways.music.playPlaylist(playlist.id, shuffle = false) },
    MenuItem(stringResource(R.string.menu_play_next)) { ways.music.queuePlaylist(playlist.id, next = true) },
    MenuItem(stringResource(R.string.menu_add_to_queue), Lucide.Plus) { ways.music.queuePlaylist(playlist.id, next = false) },
    playOn(ways, playlist.title) { ways.music.tracksOf(ways.music.songsOf(playlist.id)).json },
)

@Composable
fun movieMenu(ways: Ways, movie: Item): List<MenuItem> = listOfNotNull(
    MenuItem(stringResource(if (movie.isTrue("resumes")) R.string.resume else R.string.play), Lucide.Play) { ways.viewing.playMovie(movie) },
    playOn(ways, movie.title) { videoOf("movie", movie.id, movie.text("playsVideoId"), movie.title, movie) },
    favorite(ways, "movie", movie.id),
    watched(ways, "movie", movie.id, movie.isTrue("watched")),
    ways.entry(R.string.menu_details, Page.Movie(movie.id)),
)

@Composable
fun episodeMenu(ways: Ways, episode: Item): List<MenuItem> = listOfNotNull(
    MenuItem(stringResource(if (episode.isTrue("resumes")) R.string.resume else R.string.play), Lucide.Play) { ways.viewing.playEpisode(episode) },
    playOn(ways, episode.text("displayName")) { videoOf("episode", episode.id, episode.text("playsVideoId"), episode.text("fileName"), episode) },
    watched(ways, "episode", episode.id, episode.isTrue("watched")),
)

/** For what somebody has begun to watch, or the episode that follows. */
@Composable
fun begunMenu(ways: Ways, begun: Item): List<MenuItem> = listOfNotNull(
    MenuItem(stringResource(if (begun.isTrue("resumes")) R.string.resume else R.string.play), Lucide.Play) { ways.viewing.goOn(begun) },
    playOn(ways, begun.title) { videoOf(begun.text("titleKind"), begun.text("titleId"), begun.text("videoId"), begun.text("fileName"), begun) },
    watched(ways, begun.text("titleKind"), begun.text("titleId"), isWatched = false),
    if (begun.text("titleKind") == "movie") ways.entry(R.string.menu_details, Page.Movie(begun.text("titleId"))) else null,
)

@Composable
fun seriesMenu(ways: Ways, series: Item): List<MenuItem> = listOfNotNull(
    watched(ways, "series", series.id, series.items("seasons").none { it.number("watchedCount") < it.number("ownedCount") }),
    ways.entry(R.string.menu_details, Page.Series(series.id)),
)

@Composable
fun stationMenu(ways: Ways, station: Item, isStarred: Boolean): List<MenuItem> = listOf(
    MenuItem(stringResource(R.string.play), Lucide.Play) { ways.music.playStation(station) },
    MenuItem(stringResource(if (isStarred) R.string.menu_unstar else R.string.menu_star), Lucide.Star) {
        ways.music.star(station.id, !isStarred)
    },
)

/** Starts it on another device, where there is one. */
@Composable
private fun playOn(ways: Ways, title: String, parameters: suspend () -> JsonObject): MenuItem? {
    val playing = ways.personal.playing
    if (playing.devices.others.isEmpty()) return null
    return MenuItem(stringResource(R.string.menu_play_on)) { playing.start = Start(title, parameters) }
}

/** What the core's `video.open` takes, to go on where [from] was left. */
private fun videoOf(kind: String, id: String, video: String, title: String, from: Item) =
    parametersOf("videoId" to video, "titleKind" to kind, "titleId" to id, "title" to title, "position" to from.number("positionSeconds"))

@Composable
private fun queueing(ways: Ways, choice: Choice): Array<MenuItem> = arrayOf(
    MenuItem(stringResource(R.string.menu_play_next), Lucide.Play) { ways.music.queue(choice, next = true) },
    MenuItem(stringResource(R.string.menu_add_to_queue), Lucide.Plus) { ways.music.queue(choice, next = false) },
)

/** Nobody changes playlists on a TV. */
@Composable
private fun addToPlaylist(ways: Ways, kind: String, item: Item) =
    MenuItem(stringResource(R.string.menu_add_to_playlist)) { ways.personal.picker.open(kind, item) }.takeUnless { ways.personal.isShared }

/** Says what it does once the server has told whether the item is a favorite, which an open menu waits for. */
@Composable
private fun favorite(ways: Ways, kind: String, id: String): MenuItem {
    val isFavorite by produceState(false, kind, id) {
        value = try {
            ways.music.isFavorite(kind, id)
        } catch (_: ClientFailure) {
            false
        }
    }
    val text = stringResource(if (isFavorite) R.string.menu_remove_favorite else R.string.menu_add_favorite)
    return MenuItem(text, Lucide.Star) { ways.music.setFavorite(kind, id, !isFavorite) }
}

@Composable
private fun watched(ways: Ways, kind: String, id: String, isWatched: Boolean) =
    MenuItem(stringResource(if (isWatched) R.string.menu_unwatched else R.string.menu_watched), Lucide.Check) {
        ways.viewing.setWatched(kind, id, !isWatched)
    }
