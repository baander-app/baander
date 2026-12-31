package app.baander.search

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.books.AuthorRow as EbookAuthorRow
import app.baander.books.BookRow as EbookRow
import app.baander.books.BooksModel
import app.baander.books.SeriesRow as EbookSeriesRow
import app.baander.core.ClientCore
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.Shown
import app.baander.core.WhileSeen
import app.baander.core.shown
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Field
import app.baander.design.Form
import app.baander.design.Lucide
import app.baander.design.Notice
import app.baander.design.SectionTitle
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.AlbumRow
import app.baander.library.ArtistRow
import app.baander.library.Choice
import app.baander.library.Kind
import app.baander.library.LibraryModel
import app.baander.library.MovieRow
import app.baander.library.Nothing
import app.baander.library.SeriesRow
import app.baander.library.SongRow
import app.baander.library.StationRow
import app.baander.library.Ways
import app.baander.library.isPlayedAlbum
import app.baander.library.isWaiting
import app.baander.library.itemOf
import app.baander.library.rowPadding
import app.baander.listening.AuthorRow
import app.baander.listening.BookRow
import app.baander.listening.BookSeriesRow
import app.baander.listening.EpisodeRow
import app.baander.listening.ListeningModel
import app.baander.listening.ShowRow
import app.baander.reading.IssueRow
import app.baander.reading.PublicationRow
import app.baander.reading.ReadingModel
import app.baander.start.outdented
import kotlinx.coroutines.FlowPreview
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.debounce

/**
 * What was found for some words. Each part comes when it is there, and one that fails leaves the others. The server
 * refuses the search for movies to a device that [isShared], which looks through their list instead.
 */
class Found(
    core: ClientCore, library: LibraryModel, reading: ReadingModel, epubs: BooksModel, listening: ListeningModel, val words: String, isShared: Boolean = false,
) {
    private val kinds = library.kinds.orEmpty()

    val music = core.shown("search.music", "q" to words, "artists" to 3, "albums" to 4, "songs" to 5).takeIf { Kind.Music in kinds }
    val movies = (if (isShared) core.shown("movies.list", "q" to words, "limit" to MOST) else core.shown("search.movies", "q" to words))
        .takeIf { Kind.Movies in kinds }
    val series = core.shown("series.list", "q" to words, "limit" to MOST).takeIf { Kind.Tv in kinds }
    val stations = core.shown("radio.stations", "q" to words, "limit" to 3)

    /** Titles and issues of magazines, by name. */
    val named = reading.namedLike(words, MOST).takeIf { Kind.Reading in kinds && library.hasIssues }

    /** EPUB books, with their authors and series. */
    val ebooks = epubs.namedLike(words, MOST).takeIf { Kind.Reading in kinds && library.hasBooks }
    val podcasts = listening.podcastsLike(words, MOST).takeIf { Kind.Podcasts in kinds }
    val books = listening.booksLike(words, MOST).takeIf { Kind.Audiobooks in kinds }
    val parts = listOfNotNull(music, movies, series, stations, podcasts, books, ebooks, named)

    val isEmpty
        get() = parts.all { it.reading.isAnswered && it.rows.isEmpty() } &&
            hasNone(music, "artists", "albums", "songs") && hasNone(podcasts, "shows", "episodes") &&
            hasNone(books, "books", "authors", "series") && hasNone(named, "titles", "issues") &&
            hasNone(ebooks, "books", "authors", "series") &&
            movieRows.isEmpty()
    val movieRows get() = movies?.run { rows.ifEmpty { value?.items("movies").orEmpty() } }.orEmpty()

    private fun hasNone(part: Shown?, vararg lists: String) = lists.all { part?.value?.items(it).isNullOrEmpty() }

    companion object {
        const val MOST = 4
    }
}

@Stable
class SearchModel(
    private val core: ClientCore,
    private val library: LibraryModel,
    private val reading: ReadingModel,
    private val books: BooksModel,
    private val listening: ListeningModel,
    private val isShared: Boolean = false,
) {
    /** Before anything is typed. */
    val recent by lazy {
        listOf(Kind.Music, Kind.Movies).filter { it in library.kinds.orEmpty() }
            .map { core.shown("activity.recent", "mediaType" to it.key, "limit" to if (it == Kind.Music) 10 else 3) }
    }
    val field = TextFieldState()
    var found by mutableStateOf<Found?>(null)
        private set

    suspend fun follow() = field.wordsAtPauses().collect { words ->
        if (words != found?.words.orEmpty()) found = if (words.isEmpty()) null else Found(core, library, reading, books, listening, words, isShared)
    }
}

/** What is typed each time that somebody pauses, and not each letter. */
@OptIn(FlowPreview::class)
internal fun TextFieldState.wordsAtPauses(): Flow<String> = snapshotFlow { text.trim().toString() }.debounce { if (it.isEmpty()) 0 else 250 }

@Composable
fun SearchPage(model: SearchModel, ways: Ways) {
    WhileSeen(model, model::follow)
    // Android may end the app, and the model with it.
    var typed by rememberSaveable { mutableStateOf("") }
    LaunchedEffect(model) {
        if (model.field.text.isEmpty() && typed.isNotEmpty()) model.field.setTextAndPlaceCursorAtEnd(typed)
        snapshotFlow { model.field.text.toString() }.collect { typed = it }
    }
    val focus = remember { FocusRequester() }
    val keyboard = LocalFocusManager.current
    // On a tablet it stands where the other pages have their title.
    val top = if (BaanderTheme.form == Form.Tablet) 16.dp else 4.dp
    Column(Modifier.fillMaxSize()) {
        Field(
            model.field,
            stringResource(R.string.search_hint),
            Modifier.fillMaxWidth().padding(BaanderTheme.pageMargin, top, BaanderTheme.pageMargin, 4.dp).focusRequester(focus),
            showLabel = false,
            placeholder = stringResource(R.string.search_hint),
            icon = Lucide.Search,
            keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
            onSubmit = keyboard::clearFocus,
        )
        val found = model.found
        if (found == null) Recent(model, ways) else key(found.words) { Results(found, ways) }
    }
    // Somebody who comes back to what they have found wants to read it.
    LaunchedEffect(Unit) { if (model.field.text.isEmpty()) focus.requestFocus() }
}

/** What was played last. It is only a help, so nothing is said when it cannot be read. */
@Composable
private fun Recent(model: SearchModel, ways: Ways) {
    Following(*model.recent.toTypedArray())
    val played = model.recent.flatMap { it.rows }.filter { it.text("openKind") in listOf("album", "movie") }.distinctBy { it.text("openId") }
    if (played.isEmpty()) return
    LazyColumn(Modifier.fillMaxSize(), contentPadding = rowPadding) {
        val (albums, movies) = played.partition { it.isPlayedAlbum }
        group("recent", R.string.search_recent, albums.take(4) + movies) { _, row ->
            if (row.isPlayedAlbum) AlbumRow(itemOf(row), ways) else MovieRow(itemOf(row), ways)
        }
    }
}

@Composable
private fun Results(found: Found, ways: Ways) {
    val starred = ways.personal.library.starred
    Following(*found.parts.toTypedArray(), starred)
    val state = rememberLazyListState()
    val name = stringResource(R.string.search_queue, found.words)
    if (isWaiting(found.parts.any { it.reading.loading }) { state.firstVisibleItemIndex > 0 }) {
        return Skeleton(Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp))
    }
    LazyColumn(Modifier.fillMaxSize(), state, rowPadding) {
        val music = found.music?.value
        group("artists", R.string.section_artists, music?.items("artists").orEmpty()) { _, artist -> ArtistRow(artist, ways) }
        group("albums", R.string.section_albums, music?.items("albums").orEmpty()) { _, album -> AlbumRow(album, ways) }
        val songs = music?.items("songs").orEmpty()
        group("songs", R.string.section_songs, songs) { index, song ->
            SongRow(song, ways) { ways.music.play(Choice(songs, "search:${found.words}", name), index) }
        }
        missing("music", found.music, R.string.kind_music)
        group("movies", R.string.kind_movies, found.movieRows.take(Found.MOST)) { _, movie -> MovieRow(movie, ways) }
        missing("movies", found.movies, R.string.kind_movies)
        group("tv", R.string.kind_tv, found.series?.rows.orEmpty()) { _, series -> SeriesRow(series, ways) }
        missing("tv", found.series, R.string.kind_tv)
        group("radio", R.string.kind_radio, found.stations.rows) { _, station -> StationRow(station, ways, starred.rows.any { it.id == station.id }) }
        missing("radio", found.stations, R.string.kind_radio)
        podcasts(found, ways)
        audiobooks(found, ways)
        books(found, ways)
        magazines(found, ways)
        if (found.parts.any { it.reading.loading }) item("loading") { Skeleton(Modifier.padding(Space.Sm)) }
        if (found.isEmpty) item("nothing") { Nothing(stringResource(R.string.search_nothing, found.words)) }
    }
}

private fun LazyListScope.podcasts(found: Found, ways: Ways) {
    val value = found.podcasts?.value
    group("shows", R.string.search_shows, value?.items("shows").orEmpty()) { _, show -> ShowRow(show, ways) }
    group("episodes", R.string.search_episodes, value?.items("episodes").orEmpty()) { _, episode -> EpisodeRow(episode, ways, namesShow = true) }
    // It says that there are more.
    val message = value?.text("message").orEmpty()
    if (message.isNotEmpty()) {
        item("episodes message") { Text(message, TextRole.BodySm, Modifier.padding(horizontal = Space.Sm, vertical = 4.dp), BaanderTheme.colors.mutedForeground) }
    }
    missing("podcasts", found.podcasts, R.string.kind_podcasts)
}

private fun LazyListScope.audiobooks(found: Found, ways: Ways) {
    val value = found.books?.value
    group("books", R.string.kind_audiobooks, value?.items("books").orEmpty()) { _, book -> BookRow(book, ways) }
    group("authors", R.string.section_authors, value?.items("authors").orEmpty()) { _, author -> AuthorRow(author, ways) }
    group("series", R.string.section_series, value?.items("series").orEmpty()) { _, series -> BookSeriesRow(series, ways) }
    missing("audiobooks", found.books, R.string.kind_audiobooks)
}

/** Books that have the words in their names, their authors and series, and the way to the passages that have the words. */
private fun LazyListScope.books(found: Found, ways: Ways) {
    val named = found.ebooks ?: return
    val value = named.value
    group("ebooks", R.string.section_books, value?.items("books").orEmpty()) { _, book -> EbookRow(book, ways) }
    group("book authors", R.string.search_book_authors, value?.items("authors").orEmpty()) { _, author -> EbookAuthorRow(author, ways) }
    group("book series", R.string.search_book_series, value?.items("series").orEmpty()) { _, series -> EbookSeriesRow(series, ways) }
    missing("ebooks", named, R.string.section_books)
    if (!named.reading.isAnswered) return
    val message = value?.text("message").orEmpty()
    item("passages") { Inside(R.string.section_books, message.takeUnless { found.isEmpty }.orEmpty(), R.string.search_passages) { ways.open(Page.PageSearch(found.words, inBooks = true)) } }
}

/** The way into the text of what is [titled] so, below the [message] about names that nothing has. */
@Composable
private fun Inside(titled: Int, message: String, action: Int, onOpen: () -> Unit) = Column(Modifier.padding(horizontal = Space.Sm)) {
    if (message.isNotEmpty()) {
        SectionTitle(stringResource(titled), Modifier.padding(top = 8.dp))
        Text(message, TextRole.Body, color = BaanderTheme.colors.mutedForeground)
    }
    Button(stringResource(action), onOpen, Modifier.outdented(20.dp), ButtonKind.Link)
}

/** Titles and issues that have the words in their names, what the core says of missing ones, and the way to the pages that have the words. */
private fun LazyListScope.magazines(found: Found, ways: Ways) {
    val named = found.named ?: return
    val value = named.value
    group("titles", R.string.shelf_titles, value?.items("titles").orEmpty()) { _, title -> PublicationRow(title, ways) }
    group("issues", R.string.shelf_issues, value?.items("issues").orEmpty()) { _, issue -> IssueRow(issue, ways) }
    missing("reading", named, R.string.kind_reading)
    if (!named.reading.isAnswered) return
    val message = value?.text("message").orEmpty()
    // The page says already when nothing at all was found.
    item("pages") { Inside(R.string.shelf_issues, message.takeUnless { found.isEmpty }.orEmpty(), R.string.search_pages) { ways.open(Page.PageSearch(found.words)) } }
}

private fun LazyListScope.group(key: String, title: Int, rows: List<Item>, row: @Composable (Int, Item) -> Unit) {
    if (rows.isEmpty()) return
    item("$key title") { SectionTitle(stringResource(title), Modifier.padding(start = Space.Sm, top = 8.dp)) }
    itemsIndexed(rows, { index, _ -> "$key $index" }) { index, item -> row(index, item) }
}

/** Says which part of a search failed, with a way to try it again. */
private fun LazyListScope.missing(key: String, part: Shown?, title: Int) {
    val problem = part?.failure ?: return
    item("$key problem") {
        SectionTitle(stringResource(title), Modifier.padding(start = Space.Sm, top = 8.dp))
        Notice(problem.message, Modifier.padding(horizontal = Space.Sm), isError = true, action = stringResource(R.string.try_again), onAction = part::retry)
    }
}
