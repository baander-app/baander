package app.baander.listening

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.Typeface
import app.baander.FakeCore
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.client.ClientFailure
import app.baander.playing.SamplePlaying
import java.io.ByteArrayOutputStream
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

/**
 * Invented audiobooks and podcasts as the client core describes them. "The Lamp on Hollow Point" was begun and is the book of
 * [SamplePlaying], "The Garden Under Glass" is finished, and "Tide Tables for Beginners" has neither a cover nor chapters. "Harbour Talk" has two
 * seasons, and "Atlas of Small Inventions" has neither seasons nor a cover. The member has subscribed to the second, whose feed
 * does not answer and has no length for "The paper clip".
 */
class SampleListening(private val core: FakeCore) {
    class Book(
        val id: String, val title: String, val authors: List<String>, val length: String, val series: String = "", val place: String = "",
        val cover: Pair<Int, Int>? = 420 to 420, val chapters: List<Pair<String, Int>> = emptyList(), val description: String = "",
    )

    class Episode(
        val id: String, val title: String, val show: Show, val date: String, val number: Int, val length: String,
        val season: Int? = null, val chapters: List<Pair<String, Int>> = emptyList(),
    )

    class Show(val id: String, val title: String, val author: String, val hue: Float?)

    val books = listOf(
        Book(
            "lamp-1", "The Lamp on Hollow Point", listOf("Ellen Winther"), "13 h 51 min", "The Keepers", "1", 300 to 460, SamplePlaying.CHAPTERS,
            "Two keepers share a lighthouse and one lamp. When the mail boat stays away in the first winter, they find out what each of them has left out of the logbook.",
        ),
        Book("lamp-2", "A Winter Without Boats", listOf("Ellen Winther"), "11 h 5 min", "The Keepers", "2", 300 to 460),
        Book("garden", "The Garden Under Glass", listOf("Susse Wold", "Erik Mørk"), "7 h 20 min", chapters = listOf("Seeds" to 0, "Rain" to 3_600)),
        Book("tide", "Tide Tables for Beginners", listOf("Erik Mørk"), "48 min", cover = null),
        Book("ferry", "How the Last Ferry Learned to Wait: A Journal in Twelve Crossings", listOf("Susse Wold"), "9 h 2 min"),
    )
    private val harbour = Show("harbour-talk", "Harbour Talk", "Coast Radio", 200f)
    private val atlas = Show("atlas", "Atlas of Small Inventions", "Preben Kaas and Jørgen Ryg", null)
    val shows = mutableListOf(harbour, atlas)

    /** The newest first. */
    val episodes = listOf(
        Episode("froze", "The winter that the bay froze", harbour, "28 Dec 2026", 7, "18 min", 4),
        Episode("zipper", "The zipper", atlas, "27 Dec 2026", 31, "44 min"),
        Episode("ropes", "Ropes", harbour, "21 Dec 2026", 6, "41 min", 4, listOf("Arrival" to 0, "The logbooks" to 374, "A voice in the margins" to 734, "On the pier" to 1_094)),
        Episode("pier", "The old pier and everyone who ever repaired it", harbour, "14 Dec 2026", 5, "1 h 23 min", 4),
        Episode("paperclip", "The paper clip", atlas, "13 Dec 2026", 30, ""),
        Episode("salt", "Salt", harbour, "16 Nov 2026", 12, "26 min", 3),
        Episode("fog", "Fog", harbour, "9 Nov 2026", 11, "52 min", 3),
    )

    /** What is left of something begun, by its id, and what is finished. */
    val left = mutableMapOf("lamp-1" to "8 h 38 min left", "ropes" to "20 min left")
    val finished = mutableSetOf("garden", "salt")

    /** The chapter that the member stopped in, counted from 0. */
    private val stoppedIn = mapOf("lamp-1" to 3, "ropes" to 1)
    private val oldestFirst = mutableSetOf<String>()
    private val speeds = mutableMapOf<String, String>()
    private val withMessages = mutableSetOf<String>()

    /** Whether the server tells the member of new episodes of the [show]. */
    fun hasMessages(show: String) = show in withMessages

    fun into(app: TestApp) {
        SampleLibrary.into(app)
        core.show("library.mediaTypes", """{"value":{"types":$ALL,"filled":$ALL}}""")
        core.show("playback", """{"kind":""}""")
        core.show("playback.position", """{"position":0}""")
        core.show("spoken", """{"open":false,"chapters":[],"rate":1,"slowest":0.5,"fastest":3}""")
        serveBooks()
        servePodcasts()
        serveChanges()
        for ((index, book) in books.withIndex()) book.cover?.let { core.pictures["/books/${book.id}"] = cover(book.title, index * 67f, it) }
        core.pictures["/shows/harbour-talk"] = cover(harbour.title, 200f, 420 to 420)
    }

    private fun serveBooks() = with(core) {
        serve("audiobooks.continueListening") { SampleLibrary.list(books.filter { it.id in left }.map(::row)) }
        serve("audiobooks.books") { asked ->
            val found = books.filter {
                it.title.contains(asked.text("q"), ignoreCase = true) && (asked.text("author").isEmpty() || asked.text("author") in it.authors) &&
                    (asked.text("series").isEmpty() || asked.text("series") == it.series)
            }
            val sorted = when (asked.text("sort")) {
                "added_desc" -> found.reversed()
                "author_asc" -> found.sortedBy { it.authors.first() }
                "title_asc" -> found.sortedBy { it.title }
                else -> found
            }
            SampleLibrary.list(sorted.map(::row))
        }
        serve("audiobooks.authors") { asked -> SampleLibrary.list(authors().filter { it.contains(asked.text("q"), ignoreCase = true) }.map(::author)) }
        serve("audiobooks.series") { asked -> SampleLibrary.list(listOf("The Keepers").filter { it.contains(asked.text("q"), ignoreCase = true) }.map(::series)) }
        serve("audiobooks.book") { asked -> SampleLibrary.value(row(books.first { it.id == asked.text("audiobookId") })) }
        serve("search.audiobooks") { asked ->
            val words = asked.text("q")
            val lists = listOf(
                "books" to books.filter { it.title.contains(words, ignoreCase = true) }.map(::row),
                "authors" to authors().filter { it.contains(words, ignoreCase = true) }.map(::author),
                "series" to listOf("The Keepers").filter { it.contains(words, ignoreCase = true) }.map(::series),
            )
            SampleLibrary.value(lists.joinToString(prefix = "{", postfix = "}") { (name, rows) -> """"$name":[${rows.joinToString()}]""" })
        }
    }

    private fun servePodcasts() = with(core) {
        serve("podcasts.continueListening") { SampleLibrary.list(episodes.filter { it.id in left }.map { row(it) } + row(episodes.last(), isNext = true)) }
        serve("podcasts.episodes") { SampleLibrary.list(episodes.map { row(it) }) }
        serve("podcasts.shows") { asked -> SampleLibrary.list(shows.filter { it.title.contains(asked.text("q"), ignoreCase = true) }.map(::row)) }
        serve("podcasts.show") { asked -> shows.firstOrNull { it.id == asked.text("showId") }?.let { SampleLibrary.value(row(it)) } ?: GONE }
        serve("podcasts.episodesBySeason") { asked ->
            val id = asked.text("showId")
            val found = episodes.filter { it.show.id == id && it.title.contains(asked.text("q"), ignoreCase = true) }
            val seasons = (if (id in oldestFirst) found.reversed() else found).groupBy { it.season }
            val rows = seasons.map { (season, episodes) ->
                """{"key":"season $season","season":$season,"label":"${season?.let { "Season $it" }.orEmpty()}","episodes":[${episodes.joinToString { row(it) }}]}"""
            }
            SampleLibrary.list(rows, total = found.size)
        }
        serve("podcasts.episode") { asked -> SampleLibrary.value(row(episodes.first { it.id == asked.text("episodeId") })) }
        serveSubscriptions("Podcasts")
        serve("settings.listeningSpeed") { SampleLibrary.value("""{"speed":1.25}""") }
        serve("search.podcasts") { asked ->
            val shows = shows.filter { it.title.contains(asked.text("q"), ignoreCase = true) }
            val episodes = episodes.filter { it.title.contains(asked.text("q"), ignoreCase = true) }
            val message = if (episodes.isEmpty()) "" else "Showing ${episodes.size} of 40 episodes. Add a word to find fewer."
            SampleLibrary.value("""{"shows":[${shows.joinToString(transform = ::row)}],"episodes":[${episodes.joinToString { row(it) }}],"message":"$message"}""")
        }
    }

    private fun serveChanges() = with(core) {
        fun mark(name: String, id: String) = answer(name) { asked ->
            left -= asked.text(id)
            if (asked.text("finished") == "true") finished += asked.text(id) else finished -= asked.text(id)
            changed()
            "null"
        }
        mark("audiobooks.setFinished", "audiobookId")
        mark("podcasts.setFinished", "episodeId")
        answer("podcasts.setOrder") { asked ->
            if (asked.text("oldestFirst") == "true") oldestFirst += asked.text("showId") else oldestFirst -= asked.text("showId")
            changed()
            "null"
        }
        answer("podcasts.setMessages") { asked ->
            if (asked.text("notify") == "true") withMessages += asked.text("showId") else withMessages -= asked.text("showId")
            changed()
            "null"
        }
        answer("podcasts.subscribe") { """{"show":"atlas"}""" }
        answer("podcasts.bringList") {
            val size = given?.size ?: 0
            if (size == 0) throw ClientFailure(UNREADABLE, "file_unreadable")
            if (size > 4 * 1024 * 1024) throw ClientFailure(TOO_LARGE, "file_too_large")
            """{"message":"$BROUGHT"}"""
        }
        answer("podcasts.endQuestion") { asked ->
            val show = checkNotNull(asked["show"]).jsonObject.text("title")
            val library = asked["libraries"]?.jsonArray?.firstOrNull()?.jsonObject?.text("name") ?: "its library"
            """{"question":"End the subscription to $show?","confirmText":"End subscription","cancelText":"Keep it",
                "text":"The podcast goes for everybody who can open $library, with its episodes, their files and everybody's places in them."}"""
        }
        answer("podcasts.endSubscription") { asked ->
            shows.removeAll { it.id == asked.text("showId") }
            changed()
            "null"
        }
        answer("podcasts.setSpeed") { asked ->
            if (asked.text("speed").isEmpty()) speeds -= asked.text("showId") else speeds[asked.text("showId")] = asked.text("speed")
            changed()
            "null"
        }
    }

    /** "Harbour Talk" with 250 episodes, called [name] and a number, of which the core reads a hundred at a time. */
    fun serveManyEpisodes(name: String = "Episode") = core.serve("podcasts.episodesBySeason") { asked ->
        val shown = minOf(100 * (asked["parts"]?.jsonPrimitive?.int ?: 1), 250)
        val rows = (0..<shown).joinToString { row(Episode("many-$it", "$name $it", harbour, "1 Dec 2026", it, "18 min", 4)) }
        """{"rows":[{"key":"season 4","season":4,"label":"Season 4","episodes":[$rows]}],"total":250,"complete":${shown == 250},"loadingMore":false}"""
    }

    private fun authors() = books.flatMap { it.authors }.distinct().sorted()
    private fun author(name: String) = group(name, books.filter { name in it.authors }, authors = "")
    private fun series(name: String) = group(name, books.filter { it.series == name }, authors = "Ellen Winther")
    private fun group(name: String, books: List<Book>, authors: String) =
        """{"name":"$name","authorsText":"$authors","booksText":"${if (books.size == 1) "1 book" else "${books.size} books"}","coverUrl":"${coverOf(books.first())}"}"""

    private fun coverOf(book: Book) = if (book.cover == null) "" else "/books/${book.id}"

    private fun listening(id: String, length: String, chapters: List<Pair<String, Int>>): String {
        val left = left[id].orEmpty()
        val isFinished = id in finished
        val marks = listOfNotNull(
            """{"label":"Mark as finished","finished":true}""".takeIf { !isFinished },
            """{"label":"Mark as not started","finished":false}""".takeIf { isFinished || left.isNotEmpty() },
        )
        val told = chapters.withIndex().joinToString { (index, chapter) ->
            """{"number":${index + 1},"name":"${chapter.first}","start":${chapter.second}.0,"startText":"${clock(chapter.second)}"}"""
        }
        return """"lengthText":"$length","leftText":"$left","isStarted":${left.isNotEmpty()},"isFinished":$isFinished,"playText":"${if (left.isEmpty()) "Play" else "Continue"}",
            "marks":[${marks.joinToString()}],"chapters":[$told],"chapterIndex":${stoppedIn[id].takeIf { left.isNotEmpty() }}"""
    }

    private fun progressOf(id: String, length: String) = if (id in finished) "Finished" else left[id] ?: length

    private fun row(book: Book) = """{"publicId":"${book.id}","title":"${book.title}","authors":[${book.authors.joinToString { "\"$it\"" }}],
        "authorsText":"${book.authors.joinToString()}","narratorsText":"Morten Grunwald","series":"${book.series}","coverUrl":"${coverOf(book)}",
        "placeText":"${if (book.place.isEmpty()) "" else "Book ${book.place}"}","seriesText":"${if (book.series.isEmpty()) "" else "${book.series}, book ${book.place}"}",
        "factsText":"${listOf(book.length, "2019", "Slipway Press", left[book.id]).filterNotNull().joinToString(" · ")}","progressText":"${progressOf(book.id, book.length)}",
        "description":"${book.description}",${listening(book.id, book.length, book.chapters)}}"""

    private fun row(show: Show) = """{"publicId":"${show.id}","title":"${show.title}","author":"${show.author}","episodesText":"${episodes.count { it.show == show }} episodes",
        "coverUrl":"${coverOf(show)}","notes":$NOTES,"mayEnd":${show == atlas},"unansweredText":"${if (show == atlas) "Not reached since 24 December" else ""}",
        "choice":{"oldestFirst":${show.id in oldestFirst},"speed":${speeds[show.id]},"notify":${hasMessages(show.id)}}}"""

    private fun coverOf(show: Show) = if (show.hue == null) "" else "/shows/${show.id}"

    private fun row(episode: Episode, isNext: Boolean = false): String {
        val show = episode.show
        val progress = if (isNext) "Up next, ${episode.length}" else progressOf(episode.id, episode.length)
        val place = listOfNotNull(episode.season?.let { "Season $it" }, "episode ${episode.number}").joinToString()
        return """{"publicId":"${episode.id}","title":"${episode.title}","show":{"publicId":"${show.id}","title":"${show.title}"},"coverUrl":"${coverOf(show)}",
            "dateText":"${episode.date.replace("Dec", "December").replace("Nov", "November")}","lineText":"${episode.date} · Episode ${episode.number}",
            "showLineText":"${show.title} · ${episode.date}","factsText":"${listOf(episode.date, place, episode.length).filter { it.isNotEmpty() }.joinToString(" · ")}","isNext":$isNext,
            "progressText":"$progress","notes":${if (episode.chapters.isEmpty()) "[]" else NOTES},${listening(episode.id, episode.length, episode.chapters)}}"""
    }

    companion object {
        const val ALL = """["music","movies","tv","podcasts","audiobooks","ebooks"]"""
        const val NO_LIBRARY = "Subscribing to podcasts needs a podcast library that Bånder keeps itself. An administrator can create one."
        const val FEED = "https://harbour-talk.baander.app/feed"
        const val NO_PODCAST = "There is no podcast at this address. Look for a link to the feed on the page of the podcast."
        private const val GONE = """{"rows":[],"value":null,"failure":{"message":"This podcast is no longer in your libraries.","code":"","status":404}}"""
        const val LINK = "https://harbour-talk.baander.app/ropes"

        /** The notes come from outside. What would be markup elsewhere is text here. */
        private const val NOTES = """[{"text":"On the first cold morning the harbour master opens the drawer with the logbooks, and finds that <b>somebody</b> has been answering him.\n\nPictures and a map: ","address":null},
            {"text":"$LINK","address":"$LINK"},{"text":"\nMusic by Lily Broberg.","address":null}]"""

        const val BROUGHT = "Bånder adds 32 podcasts, which takes about 3 minutes. You need not wait here."
        const val UNREADABLE = "This file is empty or cannot be read."
        const val TOO_LARGE = "This file is too large for a list of podcasts."
        const val NO_ANSWER = "Nothing answered at this address. Check it, or try again later."

        /** What could not be added of a list, each podcast with the reason. */
        val REFUSED = listOf(
            "Kirsten Walther Talks to Gardeners About Everything That Grows Between Paving Stones" to NO_ANSWER,
            "Night Ferry" to NO_PODCAST,
            "Salt and Rope" to NO_ANSWER,
        )

        /**
         * The member may subscribe in these [libraries]. Without one nobody can. Of their list so many podcasts are still to come, and
         * the [refused] ones could not be added.
         */
        fun FakeCore.serveSubscriptions(
            vararg libraries: String, waiting: Int = 0, refused: List<Pair<String, String>> = emptyList(), canExport: Boolean = true,
        ) = serve("podcasts.subscriptions") {
            val listed = libraries.joinToString {
                """{"publicId":"${it.lowercase().replace(' ', '-')}","name":"$it","sharedText":"Everybody who can open $it will see this podcast."}"""
            }
            val empty = if (libraries.isEmpty()) NO_LIBRARY else "Subscribe to a podcast with its address."
            SampleLibrary.value(
                """{"maySubscribe":true,"canSubscribe":${libraries.isNotEmpty()},"emptyText":"$empty","libraries":[$listed],"subscriptions":[],
                    "canExport":$canExport,"list":${lists(waiting, refused)}}""",
            )
        }

        private fun lists(waiting: Int, refused: List<Pair<String, String>>): String {
            fun told(count: Int, what: String) = if (count == 0) "" else "$count ${if (count == 1) "podcast" else "podcasts"} of your list $what."
            val action = if (refused.isEmpty()) "" else if (refused.size == 1) "Show it" else "Show them"
            return """{"waiting":$waiting,"waitingText":"${told(waiting, if (waiting == 1) "is still to come" else "are still to come")}",
                "refused":[${refused.joinToString { (name, message) -> """{"name":"$name","message":"$message"}""" }}],
                "refusedText":"${told(refused.size, "could not be added")}","refusedAction":"$action"}"""
        }

        fun FakeCore.serveNoPodcasts() {
            for (name in listOf("podcasts.continueListening", "podcasts.episodes", "podcasts.shows")) serve(name) { SampleLibrary.list(emptyList()) }
            serveSubscriptions("Podcasts", canExport = false)
        }

        private fun JsonObject.text(name: String) = this[name]?.jsonPrimitive?.content.orEmpty()

        private fun clock(seconds: Int): String {
            val (hours, minutes) = seconds / 3_600 to seconds / 60 % 60
            return if (hours == 0) "%d:%02d".format(minutes, seconds % 60) else "%d:%02d:%02d".format(hours, minutes, seconds % 60)
        }

        /** A cover with its title and a disc on it. */
        private fun cover(title: String, hue: Float, size: Pair<Int, Int>): ByteArray {
            val (width, height) = size
            fun paint(hue: Float, value: Float) = Paint(Paint.ANTI_ALIAS_FLAG).apply { color = Color.HSVToColor(floatArrayOf(hue % 360, 0.6f, value)) }
            val picture = Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888)
            val words = Paint(Paint.ANTI_ALIAS_FLAG).apply {
                color = Color.WHITE
                textSize = 40f
                typeface = Typeface.create(Typeface.SERIF, Typeface.BOLD)
            }
            with(Canvas(picture)) {
                drawPaint(paint(hue, 0.35f))
                drawCircle(width * 0.7f, height * 0.7f, width * 0.3f, paint(hue + 40, 0.75f))
                for ((line, word) in title.split(' ').take(4).withIndex()) drawText(word, 24f, 60f + line * 46, words)
            }
            return ByteArrayOutputStream().also { picture.compress(Bitmap.CompressFormat.JPEG, 90, it) }.toByteArray()
        }
    }
}
