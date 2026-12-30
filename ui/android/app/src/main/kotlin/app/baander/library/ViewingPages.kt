package app.baander.library

import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import app.baander.Page
import app.baander.R
import app.baander.core.ClientCore
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.design.ArtworkShape
import app.baander.design.Card
import app.baander.design.ListRow
import app.baander.design.MenuItem
import app.baander.design.shelfWidth
import kotlinx.serialization.json.JsonObject

/** What a person does with films and episodes. The core opens the player for them. */
class Viewing(private val core: ClientCore, private val news: News) {
    fun playMovie(movie: Item, fromStart: Boolean = false) = open(videoOfMovie(movie, fromStart))
    fun playEpisode(episode: Item, fromStart: Boolean = false) = open(videoOfEpisode(episode, fromStart))

    /** What somebody has begun, or the episode that follows, where it was left. */
    fun goOn(begun: Item, fromStart: Boolean = false) = open(videoOfBegun(begun, fromStart))

    fun setWatched(kind: String, id: String, watched: Boolean) =
        news.work { core.perform("viewing.setWatched", "kind" to kind, "publicId" to id, "watched" to watched) }

    private fun open(video: JsonObject) = news.work { core.perform("video.open", video) }
}

// What the core's `video.open` takes. Without [fromStart] it goes on where the person left it.

internal fun videoOfMovie(movie: Item, fromStart: Boolean = false) =
    videoOf("movie", movie.id, movie.text("playsVideoId"), movie.title, movie, fromStart)

internal fun videoOfEpisode(episode: Item, fromStart: Boolean = false) =
    videoOf("episode", episode.id, episode.text("playsVideoId"), episode.text("fileName"), episode, fromStart)

internal fun videoOfBegun(begun: Item, fromStart: Boolean = false) =
    videoOf(begun.text("titleKind"), begun.text("titleId"), begun.text("videoId"), begun.text("fileName"), begun, fromStart)

private fun videoOf(kind: String, id: String, video: String, title: String, left: Item, fromStart: Boolean) = parametersOf(
    "videoId" to video, "titleKind" to kind, "titleId" to id, "title" to title, "position" to if (fromStart) 0.0 else left.number("positionSeconds"),
)

@Composable
fun MoviesHome(library: LibraryModel, ways: Ways, onSection: (Section) -> Unit) {
    val discovery = library.discovery
    val genres = library.topMovieGenres
    StartPage(listOf(library.begunMovies, discovery) + genres.map { library.moviesOf(it.text("slug")) }) {
        shelf({ stringResource(R.string.shelf_continue) }, "begun", library.begunMovies.rows) { BegunCard(it, ways) }
        shelf({ stringResource(R.string.shelf_recently_added) }, "added", discovery.value?.items("recentlyAdded").orEmpty(), { onSection(Section.AllMovies) }) {
            MovieCard(it, ways, Modifier.width(ArtworkShape.Poster.shelfWidth))
        }
        for (genre in genres) {
            val slug = genre.text("slug")
            shelf({ genre.title }, "genre $slug", library.moviesOf(slug).rows, { ways.open(Page.MovieGenre(slug, genre.title)) }) {
                MovieCard(it, ways, Modifier.width(ArtworkShape.Poster.shelfWidth))
            }
        }
    }
}

/** A film or an episode on a wide card. A press goes on with it. */
@Composable
private fun BegunCard(begun: Item, ways: Ways) {
    val series = begun.text("seriesTitle")
    val line = if (series.isEmpty()) begun.text("resumeLine") else "${begun.text("label")} · $series"
    Card(
        begun.title,
        { ways.viewing.goOn(begun) },
        Modifier.width(ArtworkShape.Wide.shelfWidth),
        line.ifEmpty { null },
        ArtworkShape.Wide,
        menu = { begunMenu(ways, begun).withStartOver(begun) { ways.viewing.goOn(begun, fromStart = true) } },
    ) { Cover(begun.text("posterUrl"), begun.title, UpperPart) }
}

/** The way back to the beginning, behind the one that goes on, for a [title] that was begun. */
@Composable
fun List<MenuItem>.withStartOver(title: Item, onStartOver: () -> Unit): List<MenuItem> =
    if (title.isTrue("resumes")) take(1) + MenuItem(stringResource(R.string.start_over), onClick = onStartOver) + drop(1) else this

@Composable
fun MovieCard(movie: Item, ways: Ways, modifier: Modifier = Modifier) = Card(
    movie.title,
    { ways.open(Page.Movie(movie.id)) },
    modifier,
    movie.text("year"),
    ArtworkShape.Poster,
    menu = { movieMenu(ways, movie).withStartOver(movie) { ways.viewing.playMovie(movie, fromStart = true) } },
) { Cover(movie.text("posterUrl"), movie.title) }

@Composable
fun MovieRow(movie: Item, ways: Ways) = ListRow(
    movie.title,
    { ways.open(Page.Movie(movie.id)) },
    subtitle = movie.text("gridLine"),
    menu = { movieMenu(ways, movie).withStartOver(movie) { ways.viewing.playMovie(movie, fromStart = true) } },
    shape = ArtworkShape.Poster,
) { Cover(movie.text("posterUrl"), movie.title) }

@Composable
fun MoviesSection(library: LibraryModel, ways: Ways) =
    LongCards(library.movies, ArtworkShape.Poster, { Nothing(stringResource(R.string.movies_empty)) }) { MovieCard(it, ways) }

@Composable
fun MovieGenresSection(library: LibraryModel, ways: Ways) {
    Following(library.movieGenres)
    val reading = library.movieGenres.reading
    Readable(library.movieGenres) {
        if (reading.isEmpty) return@Readable Nothing(stringResource(R.string.genres_empty))
        LazyColumn(Modifier.fillMaxSize(), contentPadding = rowPadding) {
            items(reading.rows) { genre ->
                ListRow(genre.title, { ways.open(Page.MovieGenre(genre.text("slug"), genre.title)) }, subtitle = genre.text("countText"))
            }
        }
    }
}

@Composable
fun FavoriteMoviesSection(library: LibraryModel, ways: Ways) =
    LongCards(library.favoriteMovies, ArtworkShape.Poster, { Nothing(stringResource(R.string.favorite_movies_empty)) }) { MovieCard(it, ways) }

@Composable
fun TvHome(library: LibraryModel, ways: Ways, onSection: (Section) -> Unit) = StartPage(listOf(library.begunEpisodes, library.upNext, library.someShows)) {
    shelf({ stringResource(R.string.shelf_continue) }, "begun", library.begunEpisodes.rows) { BegunCard(it, ways) }
    shelf({ stringResource(R.string.shelf_up_next) }, "next", library.upNext.rows) { BegunCard(it, ways) }
    shelf({ stringResource(R.string.section_shows) }, "shows", library.someShows.rows, { onSection(Section.Shows) }) {
        SeriesCard(it, ways, Modifier.width(ArtworkShape.Poster.shelfWidth))
    }
}

@Composable
fun SeriesCard(series: Item, ways: Ways, modifier: Modifier = Modifier) = Card(
    series.title,
    { ways.open(Page.Series(series.id)) },
    modifier,
    series.text("seasonCountText"),
    ArtworkShape.Poster,
    menu = { seriesMenu(ways, series) },
) { Cover(series.text("posterUrl"), series.title) }

@Composable
fun SeriesRow(series: Item, ways: Ways) = ListRow(
    series.title,
    { ways.open(Page.Series(series.id)) },
    subtitle = series.text("seasonCountText"),
    menu = { seriesMenu(ways, series) },
    shape = ArtworkShape.Poster,
) { Cover(series.text("posterUrl"), series.title) }

@Composable
fun ShowsSection(library: LibraryModel, ways: Ways) =
    LongCards(library.shows, ArtworkShape.Poster, { Nothing(stringResource(R.string.shows_empty)) }) { SeriesCard(it, ways) }
