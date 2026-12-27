package app.baander.tv

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.Shown
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.IconButton
import app.baander.design.InitialMark
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.Radius
import app.baander.design.Tabs
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Tv
import app.baander.library.AlbumModel
import app.baander.library.ArtistModel
import app.baander.library.Choice
import app.baander.library.Cover
import app.baander.library.Mosaic
import app.baander.library.MovieModel
import app.baander.library.PlaylistModel
import app.baander.library.SeriesModel
import app.baander.library.albumsText
import app.baander.library.episodeMenu
import app.baander.library.songMenu
import app.baander.start.outdented

/** A page about one item, once it is known. */
@Composable
private fun DetailPage(shown: Shown, content: @Composable (Item) -> Unit) {
    Following(shown)
    val value = shown.value
    Readable(value != null, shown.reading.failure, shown::retry) { if (value != null) content(value) }
}

@Composable
private fun Artwork(width: Dp, ratio: Float = 1f, picture: @Composable BoxScope.() -> Unit) = Box(
    Modifier.width(width).aspectRatio(ratio).clip(RoundedCornerShape(Radius.Lg)).background(BaanderTheme.colors.muted),
    content = picture,
)

/** What an item is, at the left of what it holds. */
@Composable
private fun About(content: @Composable ColumnScope.() -> Unit) = Column(
    // The rings of its buttons have room.
    Modifier.width(210.dp + PageSides * 2).fillMaxHeight().verticalScroll(rememberScrollState()).padding(PageSpace),
    content = content,
)

@Composable
private fun PlayAndShuffle(ways: TvWays, choice: Choice) = Row(Modifier.padding(top = 12.dp), Arrangement.spacedBy(10.dp)) {
    Button(stringResource(R.string.play), { ways.music.play(choice) }, Modifier.spot("play", Rank.First), ButtonKind.Primary, Lucide.Play)
    IconButton(Lucide.Shuffle, stringResource(R.string.shuffle), { ways.music.play(choice, shuffle = true) }, Modifier.spot("shuffle"))
}

@Composable
fun AlbumPage(model: AlbumModel, ways: TvWays) = DetailPage(model.album) { album ->
    val choice = Choice("album", album)
    val artist = album.text("artistName")
    Row {
        About {
            Artwork(210.dp) { Cover(album.artworkUrl, album.title) }
            Text(album.title, TextRole.TitleLg, Modifier.padding(top = 10.dp, bottom = 2.dp), heading = true)
            Quiet(listOf(artist, album.text("year")).filter { it.isNotEmpty() }.joinToString())
            if (album.isTrue("playable")) PlayAndShuffle(ways, choice)
        }
        Songs(album.items("songs"), stringResource(R.string.album_empty)) { index, song, place ->
            ListRow(
                song.title,
                { ways.music.play(choice, index) },
                place,
                // Every song of the album is by the same people, unless it says so.
                subtitle = song.text("artistName").takeIf { it.isNotEmpty() && it != artist },
                number = song.text("track").ifEmpty { "${index + 1}" },
                time = song.text("lengthText"),
                isPlaying = ways.personal.playing.isSong(song.id),
                menu = { songMenu(ways.shared, song) },
            )
        }
    }
}

@Composable
private fun Songs(songs: List<Item>, empty: String, row: @Composable (Int, Item, Modifier) -> Unit) =
    LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(PageSides, Tv.SafeAreaVertical)) {
        if (songs.isEmpty()) item("empty") { Quiet(empty) }
        itemsIndexed(songs) { index, song -> row(index, song, Modifier.spot("song $index")) }
    }

@Composable
fun PlaylistPage(model: PlaylistModel, ways: TvWays) = DetailPage(model.playlist) { playlist ->
    val songs = model.songs
    val choice = Choice(songs, playlist.id, playlist.title)
    Row {
        About {
            Artwork(210.dp) { Mosaic(playlist.texts("artworkUrls"), playlist.title) }
            Text(playlist.title, TextRole.TitleLg, Modifier.padding(top = 10.dp, bottom = 2.dp), heading = true)
            Quiet(playlist.text("detailText"))
            if (playlist.isTrue("playable")) PlayAndShuffle(ways, choice)
        }
        Songs(songs, stringResource(R.string.playlist_empty)) { index, song, place -> SongRow(song, ways, place) { ways.music.play(choice, index) } }
    }
}

@Composable
fun ArtistPage(model: ArtistModel, ways: TvWays) = DetailPage(model.artist) { artist ->
    Grid(model.albums, ArtworkShape.Square, stringResource(R.string.artist_empty), head = {
        Text(artist.title, TextRole.TitleLg, heading = true)
        Quiet(model.albums.total?.let { albumsText(it) }.orEmpty())
        PlayAndShuffle(ways, Choice("artist", artist))
    }) { album, place -> AlbumTile(album, ways, place) }
}

@Composable
fun AlbumsOfGenre(list: LongList, name: String, ways: TvWays) =
    Grid(list, ArtworkShape.Square, stringResource(R.string.genre_empty), { PageHead(name) }) { album, place -> AlbumTile(album, ways, place) }

@Composable
fun MoviesOfGenre(list: LongList, name: String, ways: TvWays) =
    Grid(list, ArtworkShape.Poster, stringResource(R.string.genre_empty), { PageHead(name) }) { movie, place -> MovieTile(movie, ways, place) }

/** What there is to say when several watch together and one of them cannot see this title. */
@Composable
private fun GroupWarning(household: HouseholdModel, kind: String, id: String) {
    LaunchedEffect(household.together.members, id) { household.look(kind, id) }
    val warning = household.together.warning
    if (warning.isNotEmpty()) Text(warning, TextRole.BodySm, Modifier.padding(top = 12.dp), BaanderTheme.colors.mutedForeground)
}

@Composable
fun MoviePage(model: MovieModel, ways: TvWays, household: HouseholdModel) = DetailPage(model.movie) { movie ->
    Row(Modifier.padding(horizontal = PageSides), Arrangement.spacedBy(28.dp)) {
        Box(Modifier.padding(vertical = Tv.SafeAreaVertical)) { Artwork(240.dp, 2f / 3f) { Cover(movie.text("posterUrl"), movie.title) } }
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(4.dp, Tv.SafeAreaVertical)) {
            Text(movie.title, TextRole.Hero, Modifier.padding(bottom = 6.dp), heading = true)
            Quiet(listOf(movie.text("detailLine"), movie.text("genreLine")).filter { it.isNotEmpty() }.joinToString(" · "))
            val about = movie.text("overview").ifEmpty { movie.text("summary") }
            if (about.isNotEmpty()) Text(about, TextRole.Body, Modifier.padding(top = 14.dp))
            GroupWarning(household, "movie", movie.id)
            val refusal = movie.items("videos").firstOrNull { it.id == movie.text("playsVideoId") }?.text("unavailableText")
            when {
                refusal == null -> Unit
                refusal.isNotEmpty() -> Quiet(refusal, Modifier.padding(top = 16.dp))
                else -> PlayMovie(movie, ways)
            }
        }
    }
}

/** Play, or for a movie that was begun Resume and Start over. */
@Composable
private fun PlayMovie(movie: Item, ways: TvWays) {
    val resumes = movie.isTrue("resumes")
    Row(Modifier.padding(top = 16.dp), Arrangement.spacedBy(12.dp)) {
        val label = stringResource(if (resumes) R.string.resume else R.string.play)
        Button(label, { ways.viewing.playMovie(movie) }, Modifier.spot("play", Rank.First), ButtonKind.Primary, Lucide.Play)
        if (resumes) Button(stringResource(R.string.start_over), { ways.viewing.playMovie(movie, fromStart = true) }, Modifier.spot("over"))
    }
    val position = movie.text("positionText")
    if (position.isNotEmpty()) {
        Text(stringResource(R.string.resume_at, position), TextRole.BodySm, Modifier.padding(top = 10.dp), BaanderTheme.colors.mutedForeground)
    }
}

@Composable
fun SeriesPage(model: SeriesModel, ways: TvWays, household: HouseholdModel) = DetailPage(model.series) { series ->
    val seasons = series.items("tabs")
    var chosen by rememberSaveable { mutableStateOf<String?>(null) }
    val open = seasons.firstOrNull { it.text("key") == (chosen ?: series.text("opensAt")) } ?: seasons.firstOrNull()
    Row {
        About {
            Artwork(150.dp, 2f / 3f) { Cover(series.text("posterUrl"), series.title) }
            Text(series.title, TextRole.TitleLg, Modifier.padding(top = 10.dp, bottom = 2.dp), heading = true)
            Quiet(listOf(series.text("seasonCountText"), series.text("episodeCountText")).filter { it.isNotEmpty() }.joinToString(" · "))
            series.item("nextEpisode")?.let { next ->
                val label = stringResource(if (next.isTrue("resumes")) R.string.resume_episode else R.string.play_episode, next.text("label"))
                Button(label, { ways.viewing.goOn(next) }, Modifier.padding(top = 12.dp).spot("play", Rank.First), ButtonKind.Primary, Lucide.Play)
            }
            GroupWarning(household, "series", series.id)
            if (series.text("overview").isNotEmpty()) Text(series.text("overview"), TextRole.BodySm, Modifier.padding(top = 12.dp))
        }
        if (open == null) return@Row
        val tabs = @Composable {
            if (seasons.size > 1) Tabs(seasons.map { it.text("label") }, seasons.indexOf(open), { chosen = seasons[it].text("key") }, Modifier.outdented(8.dp).padding(bottom = 8.dp))
        }
        LongRows(model.episodesOf(open.text("key")), "", head = tabs) { _, episode, place -> EpisodeRow(episode, ways, place) }
    }
}

@Composable
private fun EpisodeRow(episode: Item, ways: TvWays, modifier: Modifier) {
    val name = episode.text("displayName")
    val lines = listOf(episode.text("numberText"), episode.text("stateText")).filter { it.isNotEmpty() && it != name }
    ListRow(
        name,
        { ways.viewing.playEpisode(episode) },
        modifier.fillMaxWidth(),
        subtitle = lines.joinToString(" · "),
        menu = { episodeMenu(ways.shared, episode) },
        shape = ArtworkShape.Wide,
    ) {
        val still = episode.text("stillUrl")
        if (still.isEmpty()) InitialMark(name, episode.text("episodeNumber")) else Cover(still, name)
    }
}
