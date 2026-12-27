package app.baander.library

import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import app.baander.Page
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.Problem
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.CheckRow
import app.baander.design.Field
import app.baander.design.InitialMark
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.SettingRow
import app.baander.design.Space
import app.baander.design.Tabs

@Composable
fun StarredSection(library: LibraryModel, ways: Ways, onSection: (Section) -> Unit) {
    Following(library.starred)
    val reading = library.starred.reading
    Readable(library.starred) {
        if (reading.isEmpty) {
            return@Readable Nothing(stringResource(R.string.starred_empty), stringResource(R.string.starred_choose)) { onSection(Section.Stations) }
        }
        LazyColumn(Modifier.fillMaxSize(), contentPadding = rowPadding) {
            items(reading.rows) { StationRow(it, ways, isStarred = true) }
        }
    }
}

@Composable
fun StationRow(station: Item, ways: Ways, isStarred: Boolean) {
    val place = station.text("placeText")
    val format = station.text("formatText")
    val hasRoom = !BaanderTheme.hasLargeText
    ListRow(
        station.title,
        { ways.music.playStation(station) },
        subtitle = if (hasRoom) place else dotted(place, format),
        time = format.takeIf { hasRoom && it.isNotEmpty() },
        isPlaying = ways.personal.playing.isStation(station.id),
        menu = { stationMenu(ways, station, isStarred) },
    ) { InitialMark(station.title) }
}

/** The stations of the countries that a person has chosen, one country at a time. */
@Composable
fun StationsSection(library: LibraryModel, ways: Ways) {
    Following(library.countries, library.starred)
    val reading = library.countries.reading
    Readable(library.countries) {
        val unknown = subscriptionsProblem(reading.value)
        if (unknown != null) return@Readable Readable(isThere = false, unknown, library.countries::retry) {}
        val chosen = reading.rows.filter { it.isTrue("subscribed") }
        if (chosen.isEmpty()) {
            return@Readable Nothing(stringResource(R.string.stations_none), stringResource(R.string.countries_choose)) { ways.open(Page.Countries) }
        }
        var open by rememberSaveable { mutableIntStateOf(0) }
        val country = chosen.getOrElse(open) { chosen.first() }
        Column(Modifier.fillMaxSize()) {
            SettingRow(
                stringResource(R.string.countries),
                { ways.open(Page.Countries) },
                Modifier.padding(horizontal = BaanderTheme.pageMargin - Space.Sm),
                subtitle = chosen.joinToString { it.title },
            )
            if (chosen.size > 1) Tabs(chosen.map { it.title }, chosen.indexOf(country), { open = it })
            val starred = library.starred.rows.map { it.id }.toSet()
            val empty = noStationsOf(country, reading.value)
            key(country.text("code")) {
                LongRows(library.stationsOf(country.text("code")), { Nothing(stringResource(empty, country.title)) }) { _, station ->
                    StationRow(station, ways, station.id in starred)
                }
            }
        }
    }
}

/** Why nobody knows which countries are chosen, as the value of `radio.countries` tells. The countries are there all the same. */
fun subscriptionsProblem(countries: Item?): Problem? =
    countries?.takeIf { !it.isTrue("subscriptionsKnown") }?.text("subscriptionsFailure")?.takeIf { it.isNotEmpty() }?.let { Problem(it) }

/** Why there are no stations of a [country], as the value of `radio.countries` tells. */
@StringRes
fun noStationsOf(country: Item, countries: Item?): Int =
    if (country.text("code") in countries?.texts("awaited").orEmpty()) R.string.stations_awaited else R.string.stations_empty

/**
 * Those of the [countries] that somebody looks for with these [words], in the order in which they stood when the page
 * opened: the core puts the chosen ones first, and one that is pressed would move away.
 */
@Composable
fun countriesNamed(words: CharSequence, countries: List<Item>): List<Item> {
    val order = remember { countries.map { it.text("code") } }
    val byCode = countries.associateBy { it.text("code") }
    return order.mapNotNull(byCode::get).filter { it.title.contains(words.trim(), ignoreCase = true) }
}

/** Where a person chooses the countries whose stations they want. */
@Composable
fun CountriesPage(library: LibraryModel, ways: Ways, onBack: () -> Unit) {
    Following(library.countries)
    val reading = library.countries.reading
    val filter = rememberTextFieldState()
    Column(Modifier.fillMaxSize()) {
        BackBar(stringResource(R.string.countries), onBack)
        Readable(library.countries) {
            Field(
                filter,
                stringResource(R.string.countries_search),
                Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = Space.Sm),
                showLabel = false,
                placeholder = stringResource(R.string.countries_search),
                icon = Lucide.Search,
            )
            val countries = countriesNamed(filter.text, reading.rows)
            LazyColumn(Modifier.fillMaxSize(), contentPadding = rowPadding) {
                items(countries, { it.text("code") }) { country ->
                    CheckRow(
                        country.title,
                        country.isTrue("subscribed"),
                        { ways.music.chooseCountry(country, it) },
                        subtitle = country.text("stationsText"),
                    )
                }
            }
        }
    }
}
