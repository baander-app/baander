package app.baander

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import app.baander.client.ClientFailure
import java.io.ByteArrayOutputStream
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

/** An invented library: albums with their songs, artists, playlists, films, series and stations, as the core tells of them. */
object SampleLibrary {
    class Album(val id: String, val title: String, val artist: String, val year: Int, val hue: Float, vararg val songs: String)
    class Movie(val id: String, val title: String, val year: Int)

    val albums = listOf(
        Album("slate", "Brushes on Slate", "Ola Brandt Trio", 2009, 215f, "Hat on the Radiator", "Tram No. 6", "Brushes on Slate", "Ola’s Waltz"),
        Album("ferry", "Ferry Hours", "Lantern Quay", 2021, 45f, "Ferry Hours", "First Boat"),
        Album("notes", "Field Notes for Winter", "Kestrel & Pine", 2018, 150f, "Snow Fence", "Almanac for Small Hours"),
        Album("harbour", "Glass Harbour", "Mira Solberg", 2020, 185f, "Glass Harbour", "Boats We Didn’t Take", "Salt on the Windowpane"),
        Album("bloom", "Late Bloom", "Juno Vale", 2019, 340f, "After the Frost", "Borrowed Sunday"),
        Album("tide", "Low Tide Radio", "Northbound Static", 2022, 20f, "Antenna Hill", "Breakwater"),
        Album("neon", "Neon Cartography", "Sable Avenue", 2023, 265f, "Contour Lines", "Night Index"),
    )
    private val movies = listOf(
        Movie("cold", "Cold Platform", 2016), Movie("kite", "Kite Season", 2024), Movie("orchard", "Orchard Rules", 2021),
        Movie("salt", "Salt Road", 2008), Movie("lamp", "The Lamp Keeper", 2019),
    )
    private val series = listOf("watch" to "Harbour Watch", "signal" to "Signal Hill", "desk" to "The Night Desk")

    private val stations = listOf(
        station("kysten", "Radio Kysten", "Denmark · Jazz", "AAC 192 kbps"),
        station("amager", "Station Amager", "Denmark · Electronic", "AAC 256 kbps"),
        station("harbour88", "Harbour 88", "Denmark · Soul", "AAC 128 kbps"),
    )

    /** A song's row with its id, by title. */
    private val songs = albums.flatMap { album -> album.songs.indices.map { Triple(album.songs[it], "${album.id}-${it + 1}", songRow(album, it)) } }.sortedBy { it.first }
    private fun song(id: String) = songs.first { it.second == id }

    fun songsNamed(words: String) = songs.filter { it.first.contains(words, ignoreCase = true) }.map { it.third }
    fun moviesNamed(words: String) = movies.filter { it.title.contains(words, ignoreCase = true) }.map { movieRow(it) }
    fun seriesNamed(words: String) = series.filter { it.second.contains(words, ignoreCase = true) }.map { seriesRow(it) }
    fun stationsNamed(words: String) = stations.filter { it.contains(words, ignoreCase = true) }

    private const val NEXT = """{"titleKind":"episode","titleId":"s1-e4","videoId":"v4","title":"Slack Water","posterUrl":"/stills/4","label":"S01 E04",
        "seriesTitle":"Harbour Watch","positionSeconds":826,"resumes":true,"resumeLine":"S01 E04 · Harbour Watch · Resume at 13:46",
        "fileName":"Harbour Watch · S01 E04 · Slack Water"}"""

    /** The episodes of the two seasons. */
    private val PILOTS = listOf("The Pilot Boat", "Fog Signal", "A Light on Skerry Nine", "Slack Water", "The Long Mole")
    private val KEEPERS = listOf("New Keeper")

    fun list(rows: List<String>, total: Int = rows.size, value: String = "null") = """{"rows":[${rows.joinToString()}],"total":$total,"value":$value,"loading":false}"""
    fun value(value: String) = """{"value":$value,"loading":false}"""

    /** The part that is [asked] for of a thousand albums, all of which lead to the same one. */
    fun manyAlbums(asked: JsonObject): String {
        val page = asked["page"]?.jsonPrimitive?.content?.toInt() ?: 1
        val size = asked.text("limit").toInt()
        return list(((page - 1) * size until page * size).map { """{"publicId":"slate","title":"Album $it","artistName":"Somebody"}""" }, total = 1000)
    }

    /** Puts the whole library into the [app], whose account can see all kinds of media. */
    fun into(app: TestApp) = with(app.core) {
        show("session", session(PUBLIC_SERVER, MIRA))
        show("library.libraries", """{"rows":[],"loading":false}""")
        show("library.mediaTypes", """{"value":{"types":["music","movies","tv"],"filled":["music","movies","tv"]}}""")
        serveMusic(this)
        servePlaylists(this)
        serveViewing(this)
        serveRadio(this)
        for (album in albums) pictures["/covers/${album.id}"] = picture(album.hue, 300, 300)
        for ((index, title) in (movies.map { it.id } + series.map { it.first }).withIndex()) pictures["/posters/$title"] = picture(index * 47f, 200, 300)
        for (number in 1..5) pictures["/stills/$number"] = picture(190f + number * 12, 320, 180)
    }

    private fun serveMusic(core: FakeCore) = with(core) {
        serve("library.albums") { asked ->
            val artist = asked["artistId"]?.jsonPrimitive?.content?.removePrefix("artist ")
            val shown = albums.filter { artist == null || it.artist == artist }
            list((if (asked["sort"]?.jsonPrimitive?.content == "added") shown.reversed() else shown).map(::albumRow))
        }
        serve("library.album") { asked -> value(albumPage(albums.first { it.id == asked.text("publicId") })) }
        serve("library.artists") { asked ->
            val words = asked["q"]?.jsonPrimitive?.content.orEmpty()
            list(albums.map { it.artist }.filter { words in it }.sorted().map(::artistRow))
        }
        answer("library.albumArtist") { asked -> """{"publicId":"artist ${asked.getValue("album").jsonObject.text("artistName")}"}""" }
        serve("library.artist") { asked -> value(artistRow(asked.text("publicId").removePrefix("artist "))) }
        serve("library.songs") { list(songs.map { it.third }) }
        serve("library.genres") { list(listOf("Electronic", "Folk", "Indie", "Jazz").map { """{"publicId":"$it","name":"$it","slug":"${it.lowercase()}"}""" }) }
        serve("activity.recent") { asked ->
            if (asked.text("mediaType") == "movies") list(listOf(recentMovie(movies.last())))
            else list(recentAlbums())
        }
        serve("activity.notPlayed") { list(listOf(albums[0], albums[2]).map(::recentAlbum)) }
        serve("favorites.albums") { list(listOf(albumRow(albums[3]), albumRow(albums[4]))) }
        serve("favorites.artists") { list(listOf(artistRow("Mira Solberg"))) }
        serve("favorites.songs") { list(songs.take(3).map { it.third }) }
        serve("favorites.state") { value("""{"publicId":"x","favorite":false}""") }
        answer("music.tracks") { asked -> """{"sourceId":"source","name":"Name","tracks":[{"publicId":"${asked.text("kind")}"}],"index":${asked["index"] ?: 0},"notice":""}""" }
        answer("queue.add") { """{"message":"Added to the queue."}""" }
        answer("favorites.set") { asked -> """{"favorite":${asked["favorite"]},"message":"Added to Favorites."}""" }
    }

    private fun servePlaylists(core: FakeCore) {
        val lists = linkedMapOf(
            "sunday" to ("Sunday, slowly" to songs.take(5).map { it.second }),
            "train" to ("Train home" to songs.drop(4).take(4).map { it.second }),
        )
        val change = { id: String, ids: (List<String>) -> List<String> ->
            lists[id] = lists.getValue(id).let { it.first to ids(it.second) }
            core.changed()
        }
        core.serve("library.playlists") { list(lists.map { (id, list) -> playlist(id, list.first, list.second) }) }
        core.serve("library.playlist") { asked -> asked.text("publicId").let { id -> value(playlist(id, lists.getValue(id).first, lists.getValue(id).second)) } }
        core.answer("playlists.create") { asked ->
            lists["new"] = asked.text("name") to asked.texts("songIds")
            core.changed()
            """{"message":"Playlist created.","notice":"","playlist":{"publicId":"new"}}"""
        }
        core.answer("playlists.addSongs") { asked ->
            change(asked.text("publicId")) { it + asked.texts("songIds") }
            """{"message":"Added to ${lists.getValue(asked.text("publicId")).first}.","added":${asked["songIds"]}}"""
        }
        core.answer("playlists.removeSongs") { asked ->
            change(asked.text("publicId")) { it - asked.texts("songIds").toSet() }
            """{"message":"Song removed.","removed":${asked["songIds"]}}"""
        }
        core.answer("playlists.restoreSongs") { asked ->
            change(asked.text("publicId")) { asked.texts("order") }
            """{"message":"The song is back."}"""
        }
        core.answer("playlists.reorder") { asked ->
            if (asked.text("expectedRevision") != revisionOf(lists.getValue(asked.text("publicId")).second)) {
                throw ClientFailure("The playlist changed and was read again. Move the song once more.", "playlist_write_conflict", 409)
            }
            change(asked.text("publicId")) { asked.texts("songIds") }
            """{"message":"Playlist updated."}"""
        }
    }

    private fun serveViewing(core: FakeCore) = with(core) {
        serve("viewing.continueWatching") { asked ->
            if (asked.text("kind") != "movie") return@serve list(emptyList())
            list(listOf("""{"titleKind":"movie","titleId":"lamp","videoId":"video-lamp","title":"The Lamp Keeper","posterUrl":"/posters/lamp",
                "positionSeconds":2830,"resumes":true,"resumeLine":"Resume at 47:10","fileName":"The Lamp Keeper"}"""))
        }
        serve("viewing.upNext") { list(listOf(NEXT)) }
        serve("movies.discovery") {
            value("""{"recentlyAdded":[${movies.reversed().joinToString { movieRow(it) }}],
                "genres":[{"slug":"comedy","name":"Comedy","count":1},{"slug":"drama","name":"Drama","count":5}]}""")
        }
        serve("movies.list") { asked -> list((if (asked["genre"]?.jsonPrimitive?.content == "comedy") movies.take(1) else movies).map { movieRow(it) }) }
        serve("movies.allGenres") { list(listOf("Comedy" to "1 movie", "Drama" to "5 movies").map { (name, count) -> """{"slug":"${name.lowercase()}","name":"$name","countText":"$count"}""" }) }
        serve("movies.movie") { asked -> value(movieRow(movies.first { it.id == asked.text("movieId") }, if (asked.text("movieId") == "lamp") 2830 else 0)) }
        serve("favorites.movies") { list(listOf(movieRow(movies.last()))) }
        serve("series.list") { list(series.map { seriesRow(it) }) }
        serve("series.series") { asked -> value(seriesRow(series.first { it.first == asked.text("seriesId") }).dropLast(1) + ""","opensAt":"s1","nextEpisode":$NEXT}""") }
        serve("series.episodes") { asked ->
            val season = asked.text("season")
            val names = if (season == "s1") PILOTS else KEEPERS
            list(names.mapIndexed { index, name -> episode(season, index + 1, name) })
        }
        serve("series.episode") { asked ->
            val (season, number) = asked.text("episodeId").split("-e")
            val name = if (season == "s1") PILOTS[number.toInt() - 1] else KEEPERS[number.toInt() - 1]
            value(episode(season, number.toInt(), name))
        }
        answer("series.neighbours") { asked ->
            val all = PILOTS.mapIndexed { index, name -> episode("s1", index + 1, name) } + KEEPERS.mapIndexed { index, name -> episode("s2", index + 1, name) }
            val place = all.indexOfFirst { """"publicId":"${asked.getValue("episode").jsonObject.text("publicId")}"""" in it }
            val season = if (place < PILOTS.lastIndex) all.subList(0, PILOTS.size) else all
            """{"previous":${all.getOrNull(place - 1)},"following":[${season.drop(place + 1).joinToString()}]}"""
        }
    }

    private fun serveRadio(core: FakeCore) = with(core) {
        serve("radio.starredStations") { list(stations.take(1)) }
        serve("radio.countries") { countries("DK") }
        serve("radio.stations") { list(stations) }
    }

    fun countries(vararg chosen: String) = list(
        listOf("DK" to "Denmark", "NO" to "Norway", "DE" to "Germany").map { (code, name) ->
            """{"code":"$code","name":"$name","stationsText":"${name.length * 31} stations","subscribed":${code in chosen},"sourceId":null}"""
        },
        value = """{"subscribed":[${chosen.joinToString { "\"$it\"" }}],"awaited":[],"subscriptionsKnown":true,"subscriptionsFailure":""}""",
    )

    fun albumRow(album: Album) = """{"publicId":"${album.id}","title":"${album.title}","year":${album.year},"artistName":"${album.artist}",
        "artists":[{"name":"${album.artist}","role":"primary"}],"artworkUrl":"/covers/${album.id}"}"""

    private fun albumPage(album: Album) = albumRow(album).dropLast(1) + ""","playable":true,"accentColor":"#6d8ac6",
        "detailText":"${album.year} · ${album.songs.size} songs · ${album.songs.size * 4} min","songs":[${album.songs.indices.joinToString { songRow(album, it) }}]}"""

    private fun songRow(album: Album, index: Int) = """{"publicId":"${album.id}-${index + 1}","title":"${album.songs[index]}","artistName":"${album.artist}",
        "albumName":"${album.title}","albumId":"${album.id}","track":${index + 1},"length":${195 + index * 11},"lengthText":"3:${15 + index * 11}",
        "available":true,"artworkUrl":"/covers/${album.id}"}"""

    private fun artistRow(name: String) = """{"publicId":"artist $name","name":"$name","artworkUrl":"/covers/${albums.first { it.artist == name }.id}"}"""

    fun recentAlbums() = listOf(albums[5], albums[3], albums[6]).map(::recentAlbum)

    private fun recentAlbum(album: Album) = """{"title":"${album.songs[0]}","albumTitle":"${album.title}","subtitle":"${album.artist}",
        "artworkUrl":"/covers/${album.id}","openKind":"album","openId":"${album.id}"}"""

    private fun recentMovie(movie: Movie) = """{"title":"${movie.title}","subtitle":"${movie.year}","artworkUrl":"/posters/${movie.id}","openKind":"movie","openId":"${movie.id}"}"""

    private fun playlist(id: String, name: String, ids: List<String>) = """{"publicId":"$id","name":"$name","songsText":"${ids.size} songs","takesSongs":true,
        "mayEditSongs":true,"playable":${ids.isNotEmpty()},"revision":"${revisionOf(ids)}","detailText":"${ids.size} songs · ${ids.size * 4} min",
        "artworkUrls":["/covers/tide","/covers/bloom","/covers/harbour","/covers/slate"],"songs":[${ids.joinToString { song(it).third }}]}"""

    private fun revisionOf(ids: List<String>) = "r${ids.hashCode()}"

    private fun movieRow(movie: Movie, position: Int = 0) = """{"publicId":"${movie.id}","title":"${movie.title}","year":${movie.year},
        "posterUrl":"/posters/${movie.id}","gridLine":"${movie.year} · Drama","detailLine":"${movie.year} · 1h 52m · 7.8 rating","genreLine":"Drama",
        "genres":[{"slug":"drama","name":"Drama"}],"playsVideoId":"video-${movie.id}","positionSeconds":$position,"positionText":"${if (position > 0) "47:10" else ""}",
        "resumes":${position > 0},"watched":false,"videos":[{"publicId":"video-${movie.id}","unavailableText":""}],
        "overview":"A keeper alone on a skerry counts the ships that pass, until one of them answers."}"""

    private fun seriesRow(series: Pair<String, String>) = """{"publicId":"${series.first}","name":"${series.second}","posterUrl":"/posters/${series.first}",
        "seasonCountText":"2 seasons","episodeCountText":"16 episodes","overview":"A harbour town, its pilots, and a light that nobody admits to having lit.",
        "seasons":[{"publicId":"s1","watchedCount":3,"ownedCount":8}],"tabs":[{"key":"s1","label":"Season 1","number":1},{"key":"s2","label":"Season 2","number":2}]}"""

    private fun episode(season: String, number: Int, name: String): String {
        val state = if (number < 4) "Watched" else if (number == 4) "Resume at 13:46" else "2020-03-1$number"
        return """{"publicId":"$season-e$number","displayName":"$name","numberText":"Episode $number","stateText":"$state","watched":${number < 4},
            "stillUrl":"/stills/$number","playsVideoId":"v$number","positionSeconds":${if (number == 4) 826 else 0},"resumes":${number == 4},
            "positionText":"${if (number == 4) "13:46" else ""}","fileName":"Harbour Watch · S01 E0$number · $name","seriesPublicId":"watch","seriesName":"Harbour Watch",
            "seasonKey":"$season","placeLine":"Season ${season.drop(1)} · Episode $number","videos":[{"publicId":"v$number","unavailableText":""}],
            "overview":"The boat goes out on the last of the tide, and somebody has moved the light."}"""
    }

    private fun station(id: String, name: String, place: String, format: String) = """{"publicId":"$id","name":"$name","placeText":"$place","formatText":"$format"}"""

    private fun JsonObject.text(name: String) = getValue(name).jsonPrimitive.content
    private fun JsonObject.texts(name: String) = (getValue(name) as JsonArray).map { it.jsonPrimitive.content }

    /** A plain cover: a disc over two halves. */
    fun picture(hue: Float, width: Int, height: Int): ByteArray {
        val picture = Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888)
        val canvas = Canvas(picture)
        val color = { saturation: Float, value: Float ->
            Paint(Paint.ANTI_ALIAS_FLAG).apply { this.color = Color.HSVToColor(floatArrayOf(hue % 360, saturation, value)) }
        }
        canvas.drawPaint(color(0.7f, 0.35f))
        canvas.drawRect(0f, height * 0.6f, width.toFloat(), height.toFloat(), color(0.6f, 0.6f))
        canvas.drawCircle(width * 0.5f, height * 0.42f, width * 0.24f, color(0.25f, 0.95f))
        return ByteArrayOutputStream().also { picture.compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray()
    }
}
