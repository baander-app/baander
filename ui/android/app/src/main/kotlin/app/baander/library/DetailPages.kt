package app.baander.library

import android.graphics.Color.parseColor
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.ClientCore
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.LongList
import app.baander.core.Shown
import app.baander.core.shown
import app.baander.core.watch
import app.baander.design.ArtworkShape
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.InitialMark
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.MenuItem
import app.baander.design.PageArtwork
import app.baander.design.Shelf
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.design.Tabs
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.shelfWidth
import app.baander.start.outdented
import kotlinx.serialization.json.JsonNull

/** A page about one item, which has its name in its content. */
@Composable
internal fun DetailPage(shown: Shown, onBack: () -> Unit, content: @Composable (Item) -> Unit) {
    Following(shown)
    Column(Modifier.fillMaxSize()) {
        BackBar(null, onBack)
        Readable(shown) { shown.value?.let { content(it) } }
    }
}

/** The artwork of an item with its name and what is to say about it. */
@Composable
internal fun Hero(
    item: Item,
    artwork: String,
    menu: @Composable () -> List<MenuItem>,
    shape: ArtworkShape = ArtworkShape.Square,
    lines: @Composable ColumnScope.() -> Unit,
) = Row(Modifier.padding(start = Space.Sm, top = 4.dp, end = Space.Sm, bottom = Space.Md), Arrangement.spacedBy(16.dp), Alignment.Bottom) {
    PageArtwork(item.title, shape = shape, menu = menu) { Cover(artwork, item.title, whole = shape == ArtworkShape.FrontPage) }
    Column(Modifier.weight(1f)) {
        Text(item.title, if (shape == ArtworkShape.Poster) TextRole.TitleLg else TextRole.Title, heading = true)
        lines()
    }
}

@Composable
fun Quiet(text: String) {
    if (text.isNotEmpty()) Text(text, TextRole.BodySm, color = BaanderTheme.colors.mutedForeground)
}

/** What there is of these [parts], on one line. */
fun dotted(vararg parts: String) = parts.filter { it.isNotEmpty() }.joinToString(" · ")

@Composable
fun About(text: String) {
    if (text.isNotEmpty()) Text(text, TextRole.Body, Modifier.padding(Space.Sm, Space.Md).widthIn(max = 600.dp))
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
internal fun Actions(content: @Composable () -> Unit) =
    FlowRow(
        Modifier.padding(horizontal = Space.Sm, vertical = Space.Sm),
        horizontalArrangement = Arrangement.spacedBy(8.dp),
        verticalArrangement = Arrangement.spacedBy(8.dp),
    ) { content() }

@Composable
fun PlayAndShuffle(ways: Ways, choice: Choice) = Actions {
    Button(stringResource(R.string.play), { ways.music.play(choice) }, kind = ButtonKind.Primary, icon = Lucide.Play)
    Button(stringResource(R.string.shuffle), { ways.music.play(choice, shuffle = true) }, icon = Lucide.Shuffle)
}

class AlbumModel(core: ClientCore, id: String) {
    val album = core.shown("library.album", "publicId" to id)
}

@Composable
fun AlbumPage(model: AlbumModel, ways: Ways, onBack: () -> Unit) = DetailPage(model.album, onBack) { album ->
    val songs = album.items("songs")
    val choice = Choice("album", album)
    LazyColumn(Modifier.fillMaxSize(), contentPadding = rowPadding) {
        item("head") {
            Hero(album, album.artworkUrl, { albumMenu(ways, album) }) {
                val name = album.text("artistName")
                val artist = artistOf(ways, album)
                if (artist != null) {
                    Button(name, { ways.open(artist) }, Modifier.outdented(20.dp), ButtonKind.Link, role = TextRole.Body)
                } else if (name.isNotEmpty()) {
                    // As high as the way to the artist, which can take its place.
                    Box(Modifier.heightIn(min = 48.dp), Alignment.CenterStart) { Text(name, TextRole.Body) }
                }
                Quiet(album.text("detailText"))
            }
            Underline(album.text("accentColor"))
            if (album.isTrue("playable")) PlayAndShuffle(ways, choice)
            if (songs.isEmpty()) Nothing(stringResource(R.string.album_empty))
        }
        itemsIndexed(songs) { index, song ->
            Box(Modifier.padding(bottom = 2.dp)) {
                ListRow(
                    song.title,
                    { ways.music.play(choice, index) },
                    // Every song of the album is by the same people, unless it says so.
                    subtitle = song.text("artistName").takeIf { it.isNotEmpty() && it != album.text("artistName") },
                    number = song.text("track").ifEmpty { "${index + 1}" },
                    time = song.text("lengthText"),
                    isPlaying = ways.personal.playing.isSong(song.id),
                    menu = { songMenu(ways, song) },
                )
            }
        }
    }
}

/** A line in the strongest color of the cover. */
@Composable
private fun Underline(color: String) {
    val line = if (color.isEmpty()) BaanderTheme.colors.primary else Color(parseColor(color))
    Box(Modifier.padding(start = Space.Sm, end = Space.Sm, bottom = Space.Sm).fillMaxWidth().height(2.dp).background(line, RoundedCornerShape(1.dp)))
}

class ArtistModel(core: ClientCore, id: String) {
    val artist = core.shown("library.artist", "publicId" to id)
    val albums = LongList(core, "library.albums", "artistId" to id, "sort" to "year", "order" to "desc", size = 48)
}

@Composable
fun ArtistPage(model: ArtistModel, ways: Ways, onBack: () -> Unit) = DetailPage(model.artist, onBack) { artist ->
    LongCards(model.albums, ArtworkShape.Square, { Nothing(stringResource(R.string.artist_empty)) }, head = {
        Column(Modifier.outdented().padding(top = 8.dp)) {
            Text(artist.title, TextRole.TitleLg, Modifier.padding(horizontal = Space.Sm), heading = true)
            Box(Modifier.padding(horizontal = Space.Sm, vertical = 4.dp)) { Quiet(model.albums.total?.let { albumsText(it) }.orEmpty()) }
            PlayAndShuffle(ways, Choice("artist", artist))
        }
    }) { AlbumCard(it, ways) }
}

/** The albums or the movies of a genre. */
@Composable
fun GenrePage(list: LongList, name: String, shape: ArtworkShape, onBack: () -> Unit, card: @Composable (Item) -> Unit) = Column(Modifier.fillMaxSize()) {
    BackBar(null, onBack)
    LongCards(list, shape, { Nothing(stringResource(R.string.genre_empty)) }, head = {
        Text(name, TextRole.TitleLg, Modifier.padding(top = 8.dp), heading = true)
    }, card = card)
}

class MovieModel(private val core: ClientCore, private val id: String) {
    val movie = core.shown("movies.movie", "movieId" to id)

    /** Others of the movie's first genre. */
    val similar: Shown? by lazy {
        movie.value?.items("genres")?.firstOrNull()?.let { core.shown("movies.list", "genre" to it.text("slug"), "sort" to "added_desc", "limit" to 12) }
    }
    val others get() = similar?.rows.orEmpty().filter { it.id != id }
}

@Composable
fun MoviePage(model: MovieModel, ways: Ways, onBack: () -> Unit) = DetailPage(model.movie, onBack) { movie ->
    model.similar?.let { Following(it) }
    LazyColumn(Modifier.fillMaxSize(), contentPadding = rowPadding) {
        item("head") {
            Hero(movie, movie.text("posterUrl"), { movieMenu(ways, movie) }, ArtworkShape.Poster) {
                Quiet(movie.text("detailLine"))
                Quiet(movie.text("genreLine"))
            }
            PlayOrGoOn(movie) { ways.viewing.playMovie(movie, it) }
            About(movie.text("overview").ifEmpty { movie.text("summary") })
        }
        if (model.others.isNotEmpty()) {
            item("similar") {
                Shelf(stringResource(R.string.shelf_similar), Modifier.outdented(BaanderTheme.pageMargin - Space.Sm)) {
                    items(model.others) { MovieCard(it, ways, Modifier.width(ArtworkShape.Poster.shelfWidth)) }
                }
            }
        }
    }
}

/** Why a movie or an episode cannot play. Empty when it can, and null when there is nothing to play. */
fun refusalOf(title: Item): String? = title.items("videos").firstOrNull { it.id == title.text("playsVideoId") }?.text("unavailableText")

/** Play, or for something that was begun Resume and Start over. A movie or an episode that cannot play says why. */
@Composable
fun PlayOrGoOn(title: Item, onPlay: (fromStart: Boolean) -> Unit) {
    val refusal = refusalOf(title) ?: return
    if (refusal.isNotEmpty()) return Box(Modifier.padding(horizontal = Space.Sm)) { Quiet(refusal) }
    val resumes = title.isTrue("resumes")
    Actions {
        Button(stringResource(if (resumes) R.string.resume else R.string.play), { onPlay(false) }, kind = ButtonKind.Primary, icon = Lucide.Play)
        if (resumes) Button(stringResource(R.string.start_over), { onPlay(true) })
    }
    val position = title.text("positionText")
    if (position.isNotEmpty()) Box(Modifier.padding(horizontal = Space.Sm)) { Quiet(stringResource(R.string.resume_at, position)) }
}

class SeriesModel(private val core: ClientCore, private val id: String) {
    /** The core has the series before it knows what the person watches next, and so where the page opens. */
    val series = Shown(core.watch("series.series", "seriesId" to id), isWhole = { (it.value?.json?.get("opensAt") ?: JsonNull) != JsonNull })
    val isKnown get() = series.isWhole(series.reading)
    private val seasons = mutableMapOf<String, LongList>()

    fun episodesOf(season: String) = seasons.getOrPut(season) { LongList(core, "series.episodes", "seriesId" to id, "season" to season, size = 50) }
}

/**
 * Which of its seasons a page about the [series] shows, and how to choose another one. It shows none before the core
 * knows where the person is, and stays at that one when they get further meanwhile.
 */
@Composable
fun SeriesModel.openSeason(series: Item): Pair<Item?, (Item) -> Unit> {
    val tabs = series.items("tabs")
    var chosen by rememberSaveable { mutableStateOf<String?>(null) }
    val key = chosen ?: series.text("opensAt")
    val open = if (isKnown) tabs.firstOrNull { it.text("key") == key } ?: tabs.firstOrNull() else null
    LaunchedEffect(open?.text("key")) { chosen = open?.text("key") ?: chosen }
    return open to { chosen = it.text("key") }
}

@Composable
fun SeriesPage(model: SeriesModel, ways: Ways, onBack: () -> Unit) = DetailPage(model.series, onBack) { series ->
    val tabs = series.items("tabs")
    val (open, choose) = model.openSeason(series)
    val head = @Composable {
        Column {
            Hero(series, series.text("posterUrl"), { seriesMenu(ways, series) }, ArtworkShape.Poster) {
                Quiet(series.text("seasonCountText"))
                Quiet(series.text("episodeCountText"))
            }
            series.item("nextEpisode")?.let { next ->
                Actions {
                    val label = if (next.isTrue("resumes")) R.string.resume_episode else R.string.play_episode
                    Button(stringResource(label, next.text("label")), { ways.viewing.goOn(next) }, kind = ButtonKind.Primary, icon = Lucide.Play)
                }
            }
            About(series.text("overview"))
            if (tabs.size > 1) {
                Tabs(tabs.map { it.text("label") }, tabs.indexOf(open), { choose(tabs[it]) }, Modifier.outdented(BaanderTheme.pageMargin - Space.Sm))
            }
        }
    }
    if (open == null) {
        LazyColumn(contentPadding = rowPadding) {
            item { head() }
            if (!model.isKnown) item { Skeleton() }
        }
    } else {
        LongRows(model.episodesOf(open.text("key")), {}, head = head) { _, episode -> EpisodeRow(episode, ways) }
    }
}

@Composable
fun EpisodeRow(episode: Item, ways: Ways) = ListRow(
    episode.text("displayName"),
    { ways.viewing.playEpisode(episode) },
    subtitle = episodeLine(episode),
    menu = { episodeMenu(ways, episode).withStartOver(episode) { ways.viewing.playEpisode(episode, fromStart = true) } },
    shape = ArtworkShape.Wide,
) { EpisodePicture(episode) }

/** The number of an episode and how far it was watched. One without a name of its own is called by its number already. */
fun episodeLine(episode: Item) =
    listOf(episode.text("numberText"), episode.text("stateText")).filter { it.isNotEmpty() && it != episode.text("displayName") }.joinToString(" · ")

@Composable
fun BoxScope.EpisodePicture(episode: Item) {
    val name = episode.text("displayName")
    val still = episode.text("stillUrl")
    if (still.isEmpty()) InitialMark(name, episode.text("episodeNumber")) else Cover(still, name)
}
