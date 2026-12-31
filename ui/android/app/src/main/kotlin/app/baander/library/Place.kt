package app.baander.library

import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import app.baander.R

/** A part of a [Kind], as a tab under its title. */
enum class Section(@param:StringRes val title: Int) {
    Home(R.string.section_home),
    Albums(R.string.section_albums),
    Artists(R.string.section_artists),
    Songs(R.string.section_songs),
    Playlists(R.string.section_playlists),
    AllMovies(R.string.section_all_movies),
    AllTitles(R.string.section_all_titles),
    Books(R.string.section_books),
    Bookmarks(R.string.section_bookmarks),
    AllAudiobooks(R.string.section_all_audiobooks),
    Authors(R.string.section_authors),
    BookSeries(R.string.section_series),
    AllShows(R.string.section_all_shows),
    Shows(R.string.section_shows),
    Genres(R.string.section_genres),
    Favorites(R.string.section_favorites),
    Starred(R.string.section_starred),
    Stations(R.string.section_stations),
}

/**
 * A word along the lower edge of a phone, or an entry in the sidebar of a tablet. A kind with a [key], its name in the client core, is there only for an account
 * that can see a library of it.
 */
enum class Kind(@param:StringRes val title: Int, val key: String?, vararg val sections: Section) {
    Music(
        R.string.kind_music, "music",
        Section.Home, Section.Albums, Section.Artists, Section.Songs, Section.Playlists, Section.Genres, Section.Favorites,
    ),
    Movies(R.string.kind_movies, "movies", Section.Home, Section.AllMovies, Section.Genres, Section.Favorites),
    Tv(R.string.kind_tv, "tv", Section.Home, Section.Shows),
    Radio(R.string.kind_radio, null, Section.Starred, Section.Stations),
    Podcasts(R.string.kind_podcasts, "podcasts", Section.Home, Section.AllShows),
    Audiobooks(R.string.kind_audiobooks, "audiobooks", Section.Home, Section.AllAudiobooks, Section.Authors, Section.BookSeries),

    /** Magazines, newspapers and comics, and EPUB books. The core has one name for all of them. */
    Reading(R.string.kind_reading, "ebooks", Section.Home, Section.AllTitles, Section.Books, Section.Bookmarks),
    Search(R.string.kind_search, null),
    ;

    /** Nobody reads or listens to books and podcasts on a TV. */
    val isOnTv get() = this !in listOf(Podcasts, Audiobooks, Reading)
}

/** Where in the library a person is: the open kind, and in each kind the section that was shown last. */
@Stable
class Place private constructor(kind: Kind?, sections: Map<Kind, Section>) {
    /** Null until a person has chosen one. */
    private var chosen by mutableStateOf(kind)
    private val sections = mutableStateMapOf<Kind, Section>().apply { putAll(sections) }

    /** The open one of the [kinds] that the account has, or null when it can see no library and nothing is chosen. */
    fun kindAmong(kinds: List<Kind>): Kind? = chosen?.takeIf { it in kinds } ?: kinds.firstOrNull { it.key != null }

    fun sectionOf(kind: Kind): Section? = sections[kind] ?: kind.sections.firstOrNull()

    /** The open one of the [sections] that the account has of this kind. */
    fun sectionAmong(sections: List<Section>, kind: Kind): Section? = sectionOf(kind).takeIf { it in sections } ?: sections.firstOrNull()

    fun open(kind: Kind, section: Section? = null) {
        chosen = kind
        if (section != null) sections[kind] = section
    }

    /** Back leads to the first section of the kind, then to the kind that the app opens with, and then out of the app. */
    fun canGoBack(kinds: List<Kind>): Boolean {
        val kind = kindAmong(kinds) ?: return false
        return sectionOf(kind) != kind.sections.firstOrNull() || chosen.let { it != null && it != Place().kindAmong(kinds) }
    }

    fun goBack(kinds: List<Kind>) {
        val kind = kindAmong(kinds) ?: return
        val first = kind.sections.firstOrNull()
        if (sectionOf(kind) != first && first != null) sections[kind] = first else chosen = null
    }

    companion object {
        operator fun invoke() = Place(null, emptyMap())

        val Saver = listSaver<Place, String>(
            save = { place -> listOf(place.chosen?.name.orEmpty()) + place.sections.map { (kind, section) -> "${kind.name} ${section.name}" } },
            restore = { saved ->
                val sections = saved.drop(1).map { it.split(' ') }.associate { (kind, section) -> Kind.valueOf(kind) to Section.valueOf(section) }
                Place(Kind.entries.firstOrNull { it.name == saved.first() }, sections)
            },
        )
    }
}

/** The next account begins at the first kind that it can see. */
@Composable
fun rememberPlace(account: String): Place = rememberSaveable(account, saver = Place.Saver) { Place() }
