package app.baander.tv

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.key
import androidx.compose.runtime.remember
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Following
import app.baander.core.Shown
import app.baander.core.WhileSeen
import app.baander.design.Button
import app.baander.design.CheckRow
import app.baander.design.Lucide
import app.baander.design.Skeleton
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Tv
import app.baander.library.Choice
import app.baander.library.itemOf
import app.baander.search.Found
import app.baander.search.SearchModel

/** What a remote types at the left, and what that leads to beside it. */
@Composable
private fun KeysAnd(title: String, state: TextFieldState, hint: String, content: @Composable () -> Unit) = Row {
    Column(
        Modifier.width(310.dp + PageSides * 2).verticalScroll(rememberScrollState()).padding(PageSpace),
        Arrangement.spacedBy(12.dp),
    ) {
        Text(title, TextRole.TitleLg, heading = true)
        Typed(state.text.toString(), hint, icon = Lucide.Search)
        Keyboard(state, SEARCH_SIGNS, columns = 6, hasSpace = true)
    }
    content()
}

@Composable
fun SearchPage(ways: TvWays) {
    val model = ways.personal.search
    WhileSeen(model, model::follow)
    KeysAnd(stringResource(R.string.kind_search), model.field, stringResource(R.string.search_hint)) {
        val found = model.found
        if (found == null) Recent(model, ways) else key(found) { Results(found, ways) }
    }
}

/** What was played last. It is only a help, so nothing is said when it cannot be read. */
@Composable
private fun Recent(model: SearchModel, ways: TvWays) {
    Following(*model.recent.toTypedArray())
    val played = model.recent.flatMap { it.rows }.distinctBy { it.text("openId") }
    val (albums, others) = played.partition { it.text("openKind") == "album" }
    LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(vertical = Tv.SafeAreaVertical)) {
        row("recent album", albums, { stringResource(R.string.shelf_recently_played) }) { item, place -> AlbumTile(itemOf(item), ways, place) }
        row("recent movie", others.filter { it.text("openKind") == "movie" }, { stringResource(R.string.kind_movies) }) { item, place -> MovieTile(itemOf(item), ways, place) }
    }
}

@Composable
private fun Results(found: Found, ways: TvWays) {
    val starred = ways.library.starred
    Following(*found.parts.toTypedArray(), starred)
    val name = stringResource(R.string.search_queue, found.words)
    LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(vertical = Tv.SafeAreaVertical)) {
        val music = found.music?.value
        val songs = music?.items("songs").orEmpty()
        row("albums", music?.items("albums").orEmpty(), { stringResource(R.string.section_albums) }) { item, place -> AlbumTile(item, ways, place) }
        row("artists", music?.items("artists").orEmpty(), { stringResource(R.string.section_artists) }) { item, place -> ArtistTile(item, ways, place) }
        row("songs", songs, { stringResource(R.string.section_songs) }) { item, place ->
            SongTile(item, ways, place) { ways.music.play(Choice(songs, "search:${found.words}", name), songs.indexOf(item)) }
        }
        missing("music", found.music, R.string.kind_music)
        row("movies", found.movieRows.take(Found.MOST), { stringResource(R.string.kind_movies) }) { item, place -> MovieTile(item, ways, place) }
        missing("movies", found.movies, R.string.kind_movies)
        row("series", found.series?.rows.orEmpty(), { stringResource(R.string.kind_tv) }) { item, place -> SeriesTile(item, ways, place) }
        missing("series", found.series, R.string.kind_tv)
        row("stations", found.stations.rows, { stringResource(R.string.kind_radio) }) { item, place -> StationOf(item, ways, starred.rows.any { it.id == item.id }, place) }
        missing("stations", found.stations, R.string.kind_radio)
        if (found.parts.any { it.reading.loading }) item("loading") { Skeleton(Modifier.padding(PageSides, 8.dp)) }
        if (found.isEmpty) item("nothing") { Quiet(stringResource(R.string.search_nothing, found.words), Modifier.padding(horizontal = PageSides)) }
    }
}

/** Says which part of a search failed, with a way to try it again. */
private fun LazyListScope.missing(key: String, part: Shown?, title: Int) {
    val problem = part?.reading?.failure ?: return
    item("$key problem") {
        Column(Modifier.padding(PageSides, 8.dp), Arrangement.spacedBy(8.dp)) {
            Text(stringResource(title), TextRole.Title, heading = true)
            Refusal(problem.message)
            Button(stringResource(R.string.try_again), part::retry, Modifier.spot("$key again"))
        }
    }
}

/** Where a member chooses the countries whose stations they want. */
@Composable
fun CountriesPage(ways: TvWays) {
    val countries = ways.library.countries
    Following(countries)
    val filter = remember { TextFieldState() }
    val rows = countries.reading.rows
    Readable(countries.reading.isAnswered, countries.reading.failure, countries::retry) {
        // The core puts the chosen ones first, and one that is pressed would move away.
        val order = remember { rows.map { it.text("code") } }
        KeysAnd(stringResource(R.string.countries), filter, stringResource(R.string.countries_search)) {
            val byCode = rows.associateBy { it.text("code") }
            val shown = order.mapNotNull(byCode::get).filter { it.title.contains(filter.text.trim(), ignoreCase = true) }
            LazyColumn(Modifier.fillMaxSize(), contentPadding = PageSpace) {
                items(shown, { it.text("code") }) { country ->
                    Box(Modifier.padding(bottom = 2.dp)) {
                        CheckRow(
                            country.title,
                            country.isTrue("subscribed"),
                            { ways.music.chooseCountry(country, it) },
                            Modifier.spot(country.text("code")),
                            subtitle = country.text("stationsText"),
                        )
                    }
                }
            }
        }
    }
}
