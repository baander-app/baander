package app.baander.library

import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.Reading
import app.baander.core.Shown
import app.baander.core.call
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.core.shown
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject

/** What can be played or added to the queue, as the core's `music.tracks` takes it. */
@JvmInline
value class Choice private constructor(val parameters: JsonObject) {
    constructor(kind: String, item: Item) : this(parametersOf("kind" to kind, "item" to item.json))

    /** [sourceId] and [name] are those of the list that the songs are from. */
    constructor(songs: List<Item>, sourceId: String, name: String) :
        this(parametersOf("kind" to "songs", "songs" to JsonArray(songs.map(Item::json)), "sourceId" to sourceId, "name" to name))
}

/** What a person does with the music of an account. */
class MusicActions(private val core: ClientCore, private val news: News, private val viewer: String) {
    /** From the song number [index] on. The core decides on which device. */
    fun play(choice: Choice, index: Int? = null, shuffle: Boolean = false) = news.work {
        val music = tracksOf(choice, "index" to index, "shuffle" to shuffle)
        core.perform("queue.start", music.json)
        news.tell(music.text("notice"))
    }

    /** Adds the songs to the end of the queue, or with [next] right after the one that plays. */
    fun queue(choice: Choice, next: Boolean) = news.work { queueNow(choice, next) }

    fun playPlaylist(id: String, shuffle: Boolean) = news.work {
        val music = tracksOf(songsOf(id), "shuffle" to shuffle)
        core.perform("queue.start", music.json)
    }

    fun queuePlaylist(id: String, next: Boolean) = news.work { queueNow(songsOf(id), next) }

    private suspend fun queueNow(choice: Choice, next: Boolean) {
        val music = tracksOf(choice, "queue" to true)
        news.tell(core.call<Item>("queue.add", "tracks" to music.json["tracks"], "next" to next).text("message"))
    }

    /** What the core's `queue.start` takes to play the choice. */
    suspend fun tracksOf(choice: Choice, vararg how: Pair<String, Any?>): Item =
        core.call("music.tracks", JsonObject(choice.parameters + parametersOf(*how)), Item.serializer())

    suspend fun songsOf(playlist: String): Choice {
        val read = core.call<Reading>("library.playlist", "publicId" to playlist, "viewer" to viewer).value ?: Item()
        return Choice(read.items("songs"), playlist, read.title)
    }

    /**
     * The id of an album's first artist. The server names the artists of an album without their ids, so it is found by the
     * name. Null when several artists have that name, or may have it.
     */
    suspend fun artistOf(album: Item): String? {
        val name = album.items("artists").firstOrNull()?.title ?: album.text("artistName")
        if (name.isEmpty()) return null
        val found = core.call<Reading>("library.artists", "q" to name, "limit" to 100)
        return found.rows.filter { it.title == name }.singleOrNull()?.id?.takeIf { found.total <= found.rows.size }
    }

    fun playStation(station: Item) = news.work { core.perform("radio.play", "station" to station.json) }

    fun star(station: String, starred: Boolean) = news.work { core.perform(if (starred) "radio.star" else "radio.unstar", "stationId" to station) }

    /** The server fetches the stations of a country that somebody chooses. */
    fun chooseCountry(country: Item, chosen: Boolean) = news.work {
        if (chosen) core.perform("radio.subscribe", "countryCode" to country.text("code"))
        else core.perform("radio.unsubscribe", "countryCode" to country.text("code"), "sourceId" to country.json["sourceId"])
    }

    fun setFavorite(kind: String, id: String, favorite: Boolean) = news.work {
        news.tell(core.call<Item>("favorites.set", "kind" to kind, "publicId" to id, "favorite" to favorite).text("message"))
    }

    suspend fun isFavorite(kind: String, id: String): Boolean =
        core.call<Reading>("favorites.state", "kind" to kind, "publicId" to id).value?.isTrue("favorite") == true

    fun favoriteOf(kind: String, id: String): Shown = core.shown("favorites.state", "kind" to kind, "publicId" to id)

    /** The songs of an item that a person puts into a playlist. */
    suspend fun songIdsOf(kind: String, item: Item): List<String> {
        if (kind == "song") return listOf(item.id)
        return core.call<Reading>("library.album", "publicId" to item.id).value?.items("songs").orEmpty().map(Item::id)
    }

    fun addToPlaylist(playlist: String, kind: String, item: Item) = news.work {
        val songs = songIdsOf(kind, item)
        news.tell(core.call<Item>("playlists.addSongs", "publicId" to playlist, "songIds" to songs).text("message"))
    }

    fun removeFromPlaylist(playlist: Item, song: Item) = news.work {
        val order = playlist.items("songs").map(Item::id)
        val removed = core.call<Item>("playlists.removeSongs", "publicId" to playlist.id, "songIds" to listOf(song.id))
        news.tell(removed.text("message"), isError = removed.item("refusal") != null) {
            restore(playlist.id, removed.texts("removed"), order)
        }
    }

    private fun restore(playlist: String, songs: List<String>, order: List<String>) = news.work {
        val restored = core.call<Item>("playlists.restoreSongs", "publicId" to playlist, "songIds" to songs, "order" to order)
        news.tell(restored.text("message"))
    }
}
