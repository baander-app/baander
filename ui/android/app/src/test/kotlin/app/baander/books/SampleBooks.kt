package app.baander.books

import android.content.Context
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.unit.dp
import app.baander.FakeCore
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.client.ClientFailure
import app.baander.design.Text
import app.baander.design.TextRole
import kotlin.math.roundToInt
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

private fun JsonObject.words(name: String): String = (this[name] as? JsonPrimitive)?.contentOrNull.orEmpty()

/**
 * Invented books, and the reader of the client core with as much of it as a page needs: "The Lighthouse Keeper" was begun,
 * "Winter Ferries" was read, and "The Locked Chest" is protected. Each of the [COUNT] pages of a book has 1,000 characters
 * of its only section. The pages are drawn here, in place of the browser view.
 */
class SampleBooks(private val core: FakeCore) : BookDrawing {
    class Book(val id: String, val title: String, val author: String, val number: String, val hue: Float, val problem: String = "")

    private val books = listOf(
        Book("keeper", "The Lighthouse Keeper", "Ghita Nørby", "2.5", 205f), Book("ferries", "Winter Ferries", "Ghita Nørby", "3", 250f),
        Book("letters", "Letters from the Harbour Office, with a Map of the Quays", "Ove Sprogøe", "", 30f),
        Book("chest", "The Locked Chest", "Bodil Udsen", "", 330f, problem = "Protected against copying"),
    )

    /** The page that somebody has reached in each book, the books that they have read, and those that they love. */
    val pages = mutableMapOf("keeper" to 12)
    val read = mutableSetOf("ferries")
    val loved = mutableSetOf<String>()

    class Mark(val book: String, val key: String, val page: Int, var note: String, var color: String = "", val text: String = "") {
        val isHighlight get() = color.isNotEmpty()

        /** The first words at a bookmark, as long as its note does not tell more. */
        val words get() = if (isHighlight || note.isNotEmpty()) "" else PARAGRAPHS[page % PARAGRAPHS.size]

        /** What the server calls it. */
        val id get() = "id-$key"
    }

    val marks = mutableListOf(
        Mark("keeper", "bookmark-9", 9, ""), Mark("keeper", "highlight-1", 12, "Read this to Ove", "green", "the lamp had to be lit before the first boat"),
        Mark("ferries", "bookmark-3", 3, "The timetable of 1911"),
    )

    /** Why the server changes no mark. */
    var refusal: String? = null

    // The open book
    private var asked: JsonObject? = null
    private val open get() = books.first { it.id == asked?.words("bookId") }
    private var page = 0
    private var turned = false
    private val jumps = mutableListOf<Int>()
    private var size = 0f to 0f
    var status = "reading"
    var message = ""
    var isFixed = false

    /** A book of pictures alone has none. */
    var hasWords = true
    var isMirrored = false
    var failedText = ""
    val view = mutableMapOf(
        "pages" to "fitting", "size" to "100", "margins" to "normal", "lines" to "printed", "typeface" to "printed", "paper" to "printed",
        "panel" to "contents",
    )
    private var selected: String? = null
    private var opened: String? = null

    /** The find that somebody has stepped to, by its place in the list, and how often the controls had a reason to come back. */
    private var chosenFind: Int? = null
    private var wakes = 0
    val searchedBefore = mutableListOf("the lamp", "ferry")

    /** The new bookmark that offers a note, and the part of a page that is enlarged. */
    private var offered: Mark? = null
    private var enlarged = ""
    var placeProblem = ""

    /** Why the selected words cannot be highlighted. */
    var problem = ""
    private var hasNote = false
    private var link: String? = null
    private var taps = 0
    private var hasCursor = false
    private var shownCount = 0

    /** How long the controls stay, in milliseconds. */
    var controlsRest = 3_000

    /** Whether the pages turn without a movement, once the app has said so. */
    var isStill: Boolean? = null
        private set
    private var spoken = 0 to ""
    private var words = ""

    /** What the core asks of the engine, and what the engine has got of that. */
    private val waiting = mutableListOf<String>()
    private var commands = 0
    val sent = mutableListOf<String>()
    val engine = PageEngine { sent += it }

    /** Why the device can show no book. */
    var browser: BrowserProblem? = null

    /** With [hasIssues] the app has its magazines already. */
    fun into(app: TestApp, hasIssues: Boolean = false) {
        if (!hasIssues) SampleLibrary.into(app)
        core.show("library.mediaTypes", """{"value":{"types":[],"filled":["music","movies","tv","ebooks"],"reading":{"issues":$hasIssues,"books":true}}}""")
        serveLists()
        serveReader()
        serveMarks()
        for (book in books) core.pictures["/books/${book.id}"] = SampleLibrary.picture(book.hue, 200, 300)
    }

    private fun row(book: Book, more: String = ""): String {
        val at = pages[book.id]
        val isRead = book.id in read
        val isFinished = isRead && at == null
        val progress = at?.let { "${percent(it)} read" }.orEmpty()
        val marks = listOfNotNull(
            """{"label":"Mark as read","read":true}""".takeIf { !isFinished }, """{"label":"Mark as unread","read":false}""".takeIf { isRead || at != null },
        ).takeIf { book.problem.isEmpty() }.orEmpty()
        val series = if (book.number.isEmpty()) "" else SERIES
        return """{"publicId":"${book.id}","title":"${book.title}","authors":["${book.author}"],"authorsText":"${book.author}","series":"$series",
            "numberText":"${if (series.isEmpty()) "" else "Book ${book.number}"}","seriesText":"${if (series.isEmpty()) "" else "$SERIES, book ${book.number}"}",
            "language":"en","coverUrl":"/books/${book.id}","isReadable":${book.problem.isEmpty()},"problemText":"${book.problem}","isRead":$isRead,"isBegun":${at != null},
            "stateText":"${book.problem.ifEmpty { if (isFinished) "Read" else progress }}","factsText":"2019 · Strandforlaget",
            "openText":"${if (at != null) "Continue" else if (isRead) "Read again" else "Read"}","readMarks":[${marks.joinToString()}],"favorite":${book.id in loved},
            "reading":{"updatedAt":"2026-12-31T10:00:00+00:00"}$more}"""
    }

    private fun group(name: String, own: List<Book>, authors: String = "") =
        """{"name":"$name","authorsText":"$authors","booksText":"${own.size} ${if (own.size == 1) "book" else "books"}","coverUrl":"/books/${own.first().id}"}"""

    private fun named(words: String) = books.filter { "${it.title} ${it.author}".contains(words, ignoreCase = true) }
    private fun authors(words: String) = books.groupBy { it.author }.filter { it.key.contains(words, ignoreCase = true) }.map { (name, own) -> group(name, own) }
    private fun series(words: String) =
        listOf(group(SERIES, books.filter { it.number.isNotEmpty() }, "Ghita Nørby")).filter { SERIES.contains(words, ignoreCase = true) }

    private fun list(rows: List<String>, none: String) = SampleLibrary.list(rows, value = """{"message":"${if (rows.isEmpty()) none else ""}"}""")

    private fun serveLists() = with(core) {
        serve("books.continueReading") { list(books.filter { it.id in pages }.map(::row), "") }
        serve("books.books") { asked ->
            val shown = named(asked.words("q")).filter { "loved" !in asked || it.id in loved }
                .filter { "author" !in asked || it.author == asked.words("author") }.filter { "series" !in asked || it.number.isNotEmpty() }
            val none = if ("loved" in asked) "You have no favorite books yet." else NOT_NAMED
            list((if (asked.words("sort") == "author_asc") shown.sortedBy { it.author } else shown).map(::row), none)
        }
        serve("books.authors") { list(authors(it.words("q")), "No authors have this name.") }
        serve("books.series") { list(series(it.words("q")), "No series have this name.") }
        serve("books.book") { asked ->
            val book = books.first { it.id == asked.words("bookId") }
            val more = ""","description":"A keeper, a lamp and a ferry that is late.","sharesText":"Begins at","chapters":[${chapters(pages[book.id]).joinToString()}]"""
            SampleLibrary.value(row(book, more))
        }
        serve("search.books") { asked ->
            val words = asked.words("q")
            val hasNone = named(words).isEmpty() && authors(words).isEmpty() && series(words).isEmpty()
            SampleLibrary.value(
                """{"books":[${named(words).joinToString { row(it) }}],"authors":[${authors(words).joinToString()}],"series":[${series(words).joinToString()}],
                    "message":"${if (hasNone) "No books for “$words”." else ""}"}""",
            )
        }
        serve("books.search") { asked ->
            if (asked.words("q") == "the") return@serve list(emptyList(), TOO_COMMON)
            if ("lamp" !in asked.words("q")) return@serve list(emptyList(), "No book has these words.")
            val rows = listOf(books[0] to 3, books[2] to 1).map { (book, count) ->
                """{"book":${row(book)},"finds":[${LAMPS.take(count).joinToString { find(it) }}],"allText":"${if (count == 3) "All finds in this book" else ""}"}"""
            }
            SampleLibrary.list(rows, value = """{"message":"2 books"}""")
        }
        answer("books.setRead") { asked ->
            val id = asked.words("bookId")
            pages.remove(id)
            if (asked.words("read") == "true") read += id else read -= id
            changed()
            "null"
        }
        answer("favorites.set") { asked ->
            val isLoved = asked.words("favorite") == "true"
            if (isLoved) loved += asked.words("publicId") else loved -= asked.words("publicId")
            changed()
            """{"favorite":$isLoved,"message":"${if (isLoved) "Added to Favorites." else "Removed from Favorites."}"}"""
        }
    }

    private fun chapters(at: Int?) = CHAPTERS.mapIndexed { index, chapter ->
        val next = CHAPTERS.drop(index + 1).firstNotNullOfOrNull { it.page } ?: (COUNT + 1)
        """{"key":"$index","index":$index,"title":"${chapter.title}","level":${chapter.level},"place":${chapter.page?.let(::placeAt)},
            "shareText":"${chapter.page?.let(::percent).orEmpty()}","current":${at != null && chapter.page != null && at in chapter.page until next}}"""
    }

    private fun chapterAt(page: Int) = CHAPTERS.indexOfLast { it.page != null && it.page <= page }
    private fun placeAt(page: Int) = """{"section":1,"character":${page * 1000}}"""
    private fun pageAt(place: JsonObject) = place.words("character").toInt() / 1000
    private fun percent(page: Int) = "${100 * page / COUNT}\u00a0%"
    private fun titleAt(page: Int) = CHAPTERS.getOrNull(chapterAt(page))?.title.orEmpty()
    private fun nameOf(page: Int) = listOf(titleAt(page), percent(page)).filter { it.isNotEmpty() }.joinToString()

    private fun find(page: Int, index: Int = 0) =
        """{"index":$index,"chosen":${index == chosenFind},"key":"1-${page * 1000}","title":"${nameOf(page)}","place":${placeAt(page)},"shown":${asked != null && page in inSight()},
            "line":[{"text":"…and said that ","match":false},{"text":"the lamp","match":true},{"text":" had burned <i>all</i> night, whatever the harbour office wrote…","match":false}]}"""

    private val hasPair get() = view["pages"] == "two" || view["pages"] == "fitting" && size.first >= 880
    private fun inSight() = if (hasPair) (page - page % 2).let { it..it + 1 } else page..page
    private fun textOf(page: Int) = PARAGRAPHS.indices.joinToString("\\n") { PARAGRAPHS[(page + it) % PARAGRAPHS.size] }

    private fun goTo(wanted: Int, isJump: Boolean) {
        val next = wanted.coerceIn(0, COUNT)
        if (isJump && next !in inSight()) jumps += page
        page = next
        turned = turned || !isJump
        selected = null
        opened = null
        hasNote = false
    }

    /** Does what the core does on its own, without a page that asks for it. */
    private fun change(change: () -> Unit) {
        change()
        core.changed()
    }

    fun select(words: String) = change { selected = words }
    fun pressMark(key: String) = change { opened = key }
    fun enlarge(part: String) = change { enlarged = part }
    fun pressNote() = change { hasNote = true }

    /** Another page comes into sight whose place has the same words. */
    fun turnWithinAPercent() = change { shownCount++ }
    fun pressLink(address: String) = change { link = address }
    fun fail(text: String) = change { failedText = text }

    /** The files of the book are there. */
    fun prepare() = change { status = "reading" }

    private fun serveReader() = with(core) {
        serve("books.reader") { asked ->
            if (asked != this@SampleBooks.asked) {
                this@SampleBooks.asked = asked
                page = asked["place"]?.let { pageAt(it.jsonObject) } ?: pages[open.id] ?: 0
                words = asked.words("q")
                chosenFind = null
                offered = null
                enlarged = ""
                turned = false
                jumps.clear()
            }
            state()
        }
        serve("books.contents") {
            """{"loading":false,"message":"","sharesText":"Begins at","current":${chapterAt(page).takeIf { it >= 0 }},"rows":[${chapters(page).joinToString()}]}"""
        }
        serve("books.readerSearch") {
            val finds = found
            val message = if (words.isEmpty()) "" else if (finds.isEmpty()) "The book does not have these words." else "${finds.size} finds"
            """{"words":"$words","message":"$message","finds":[${finds.withIndex().joinToString { (index, page) -> find(page, index) }}]}"""
        }
        serve("reader.lastSearches") {
            """{"title":"Last searches","words":[${searchedBefore.joinToString { "\"$it\"" }}],"forgetText":"Forget these searches"}"""
        }
        answer("books.takeCommands") { "[${waiting.joinToString()}]".also { waiting.clear() } }
        answer("books.nameShare") { """{"text":"${nameOf((it.words("share").toFloat() * COUNT).roundToInt())}"}""" }
        answer("books.selectedText") { """{"text":"${selected ?: marks.first { it.key == opened }.text}","message":"Copied"}""" }
        fun act(name: String, change: (JsonObject) -> Unit) = answer("books.$name") {
            change(it)
            changed()
            "null"
        }
        act("hear") { asked ->
            val event = asked.getValue("event").jsonObject
            if (event.words("type") == "ready") {
                waiting += """{"type":"open","title":"${open.title}"}"""
                commands++
            }
            if (event.words("type") == "tap") taps++
        }
        act("resize") {}
        answerMouse()
        act("turn") { goTo(page + it.words("step").toInt() * inSight().count(), isJump = false) }
        act("goTo") { asked ->
            asked["place"]?.let { goTo(pageAt(it.jsonObject), isJump = true) }
            asked["share"]?.let { goTo((it.jsonPrimitive.content.toFloat() * COUNT).roundToInt(), isJump = true) }
            asked["by"]?.let { goTo(page + if (it.jsonPrimitive.content.startsWith('-')) -1 else 1, isJump = true) }
        }
        act("goBack") { page = jumps.removeLastOrNull() ?: page }
        act("setView") { for ((name, value) in it) view[name] = value.jsonPrimitive.content }
        act("setStill") {
            if (this@SampleBooks.asked == null) throw ClientFailure("No book is open.", "no_book")
            isStill = it.words("still").toBoolean()
        }
        act("setSystemTextSize") {}
        act("press") { press(it.words("key")) }
        act("find") { search(it.words("q")) }
        act("goToFind") { goToFind(it.words("index").toInt()) }
        answer("books.stepFind") { """{"stepped":${stepFind(it.words("step").toInt())}}""" }
        answer("books.enterSearch") { asked ->
            val isStep = words.isNotEmpty() && asked.words("q") == words && stepFind(1)
            if (!isStep) search(asked.words("q"))
            """{"stepped":$isStep}"""
        }
        act("findSelected") {
            search(selected.orEmpty())
            selected = null
        }
        act("endNoteOffer") { offered = null }
        act("shrink") { enlarged = "" }
        answer("books.marksText") { """{"text":"The Lighthouse Keeper\\n\\nThe Road North, 22 %","message":"Copied"}""" }
        act("closeNote") { hasNote = false }
        act("goToNote") { goTo(NOTES, isJump = true) }
        act("closeLink") { link = null }
        act("retrySections") { failedText = "" }
    }

    private val found get() = if ("lamp" in words) LAMPS else emptyList()

    private fun search(sought: String) {
        words = sought
        chosenFind = null
        if (words.isNotEmpty() && words !in searchedBefore) searchedBefore.add(0, words)
        core.changed()
    }

    /** All steps of one search are one jump. */
    private fun goToFind(index: Int) {
        if (found[index] !in inSight()) {
            val before = jumps.size
            goTo(found[index], isJump = true)
            if (chosenFind != null) while (jumps.size > before) jumps.removeAt(jumps.lastIndex)
        }
        chosenFind = index
        wakes++
    }

    private fun stepFind(step: Int): Boolean {
        val at = chosenFind ?: (found.indexOfFirst { it >= page } - if (step > 0) 1 else 0)
        if (at + step !in found.indices) return false
        goToFind(at + step)
        core.changed()
        return true
    }

    private val findStrip: String
        get() {
            if (found.isEmpty()) return "null"
            val at = chosenFind
            return """{"text":"${if (at == null) "${found.size} finds" else "${at + 1} of ${found.size}"}","hasPrevious":${at != 0},"hasNext":${at != found.lastIndex}}"""
        }

    /** Once the text is over, in front of the notes: the next book of the series that can be read, or all of them. */
    private val wayOn: String
        get() {
            if (inSight().last < NOTES) return "null"
            val next = books.filter { it.number.isNotEmpty() && it.number > open.number }.takeIf { open.number.isNotEmpty() }?.firstOrNull()
            return if (next == null) """{"label":"All books","bookId":"","name":""}""" else """{"label":"Next book","bookId":"${next.id}","name":"${next.title}","language":"en"}"""
        }

    private fun press(key: String) = when (key) {
        "right", "pageDown" -> goTo(page + 1, isJump = false)
        "left", "pageUp" -> goTo(page - 1, isJump = false)
        "enter" -> {
            hasCursor = true
            spoken = spoken.first + 1 to "keeper"
        }
        "escape" -> when {
            hasNote -> hasNote = false
            selected != null || opened != null -> {
                selected = null
                opened = null
            }
            else -> hasCursor = false
        }
        else -> Unit
    }

    private fun serveMarks() = with(core) {
        serve("books.marks") { asked -> list(marks.filter { it.book == asked.words("bookId") }.sortedBy { it.page }.map { row(it) }, NO_MARKS) }
        serve("books.allMarks") { asked ->
            val found = marks.filter { "${it.note} ${it.text}".contains(asked.words("q"), ignoreCase = true) }
            list(found.map { mark -> books.first { it.id == mark.book }.let { row(mark, ""","bookName":"${it.title}","language":"en","coverUrl":"/books/${it.id}"""") } }, NO_MARKS)
        }
        fun change(name: String, change: (JsonObject) -> String) = answer("books.$name") { asked ->
            refusal?.let { throw ClientFailure(it, "server_error", 500) }
            change(asked).also { changed() }
        }
        val removed = mutableMapOf<String, Mark>()
        fun remove(gone: List<Mark>, message: String): String {
            marks -= gone.toSet()
            for (mark in gone) removed[mark.key] = mark
            return """{"message":"$message","restore":{"bookId":"${gone.first().book}","marks":[${gone.joinToString { "\"${it.key}\"" }}]}}"""
        }
        core.answer("reader.gestures") { """{"title":"Reading by touch","rows":[{"hand":"Swipe","effect":"Turn the page"},{"hand":"Tap on a picture or a table","effect":"Make it larger, and go back"}]}""" }
        change("switchBookmark") { asked ->
            val meant = asked["page"]?.jsonPrimitive?.int?.let { index -> inSight().elementAt(index) }
            val inSight = marks.filter { it.book == open.id && !it.isHighlight && if (meant == null) it.page in inSight() else it.page == meant }
            if (inSight.isNotEmpty()) return@change remove(inSight, "The bookmark was removed")
            val at = meant ?: page
            val made = Mark(open.id, "bookmark-$at", at, "").also { marks += it }
            offered = made
            """{"message":"The page is bookmarked","mark":${row(made)}}"""
        }
        change("removeMark") { asked ->
            opened = null
            remove(listOf(marked(asked)), "The mark was removed")
        }
        change("restoreMarks") { asked ->
            for (key in asked.getValue("marks") as JsonArray) marks += removed.getValue(key.jsonPrimitive.content)
            """{"message":""}"""
        }
        change("highlight") { asked ->
            val note = asked.words("note")
            marks += Mark(open.id, "highlight-${marks.size}", page, note, asked.words("color"), selected.orEmpty())
            selected = null
            """{"message":"${if (note.isEmpty()) "" else "The note was saved"}"}"""
        }
        change("changeMark") { asked ->
            val mark = marked(asked)
            asked["note"]?.let { mark.note = it.jsonPrimitive.content }
            asked["color"]?.let { mark.color = it.jsonPrimitive.content }
            """{"message":"${if ("note" in asked) "The note was saved" else ""}"}"""
        }
    }

    /** The keys are known for the open book only. */
    private fun marked(asked: JsonObject) = marks.firstOrNull {
        if ("markId" in asked) it.id == asked.words("markId") else it.key == asked.words("key") && this.asked != null && it.book == open.id
    } ?: throw ClientFailure("This bookmark is no longer there.", "mark_gone")

    private fun row(mark: Mark, more: String = ""): String {
        val kind = if (mark.isHighlight) "highlight" else "bookmark"
        val title = if (mark.isHighlight) "${mark.color.replaceFirstChar(Char::uppercase)} highlight" else "Bookmark"
        val label = listOf(title, nameOf(mark.page), mark.text, mark.note, mark.words).filter { it.isNotEmpty() }.joinToString()
        return """{"key":"${mark.key}","markId":"${mark.id}","bookId":"${mark.book}","kind":"$kind","color":"${mark.color}","note":"${mark.note}",
            "text":"${mark.text}","words":"${mark.words}","title":"${nameOf(mark.page)}","label":"$label","place":${placeAt(mark.page)},
            "shown":${mark.book == asked?.words("bookId") && mark.page in inSight()},"noteText":"${noteText(mark)}","removeText":"Remove the $kind"$more}"""
    }

    private fun noteText(mark: Mark) = if (mark.note.isEmpty()) "Add a note" else "Edit the note"
    private fun notedOn(page: Int) = marks.firstOrNull { it.book == open.id && !it.isHighlight && it.page == page && it.note.isNotEmpty() }
    private fun labelOf(page: Int, name: String) = if (notedOn(page) != null) "Edit the note of $name" else if (isBookmarked(page)) "Remove the bookmark" else "Bookmark $name"
    private fun isBookmarked(page: Int) = marks.any { it.book == open.id && !it.isHighlight && it.page == page }

    private fun state(): String {
        val facts = """"status":"$status","book":${row(open)},"openingText":"Opening the book…","message":"$message","mayRetry":${status == "failed"},"commands":$commands"""
        if (status != "reading") return "{$facts}"
        val (width, height) = size
        val seen = inSight()
        val wide = if (hasPair) width / 2 else width
        val sheets = seen.joinToString { at ->
            val isRight = hasPair && (at % 2 == 1) != isMirrored
            """{"left":${if (isRight) wide else 0},"top":0,"width":$wide,"height":$height,"text":"${textOf(at)}",
                "bookmarked":${isBookmarked(at)},"noted":${notedOn(at)?.let(::row) ?: "null"},"ribbonButton":${hasPair || notedOn(at) != null},
                "bookmarkLabel":"${labelOf(at, if (!hasPair) "this page" else if (isRight) "the right page" else "the left page")}","ribbonAtLeft":${hasPair && !isRight}}"""
        }
        val isMarked = seen.any(::isBookmarked)
        fun turn(goesOn: Boolean) =
            """{"step":${if (goesOn) 1 else -1},"label":"${if (goesOn) "Next page" else "Previous page"}","possible":${if (goesOn) seen.last < COUNT else seen.first > 0}}"""
        val box = """{"left":60,"top":${height * 0.4f},"width":${wide * 0.6f},"height":26}"""
        val question = link?.let { """{"title":"Open ${it.substringAfter("//").substringBefore('/')} in the browser?","address":"$it","confirm":"Open"}""" }
        return """{$facts,"chapterText":"${titleAt(page)}","shareText":"${percent(seen.last)}","timeLeftText":"12 minutes left in this chapter",
            "share":${page / COUNT.toFloat()},"placeText":"${nameOf(page)}","shownText":"${nameOf(page)}${if (isMarked) ", bookmarked" else ""}","shownCount":$shownCount,
            "pages":[${if (width > 0) sheets else ""}],"rightToLeft":$isMirrored,"leftTurn":${turn(goesOn = isMirrored)},"rightTurn":${turn(goesOn = !isMirrored)},
            "bookmark":{"page":0,"set":$isMarked,"label":"${if (isMarked) "Remove the bookmark" else "Bookmark this page"}"},
            ${returnName()},"controlsRest":$controlsRest,"turned":$turned,"fixed":$isFixed,"offersSearch":$hasWords,"failedText":"$failedText",
            "wordCursor":$hasCursor,"viewChoices":{$CHOICES},
            "view":{${view.entries.joinToString { (name, value) -> "\"$name\":\"$value\"" }}},
            "viewHeadings":{"pages":"Pages","size":"Text size, ${view["size"]} %","margins":"Margins","lines":"Lines","paper":"Paper","typeface":"Typeface"},
            "sizeSteps":[{"size":110,"label":"Larger","possible":true},{"size":90,"label":"Smaller","possible":true},
                {"size":100,"label":"Back to 100 %","possible":${view["size"] != "100"}}],
            "selection":${selection(box)},"note":${if (hasNote) """{"title":"Note 1","goText":"Go to the note","box":$box,"paragraphs":$NOTE}""" else "null"},
            "link":$question,"taps":$taps,"wakes":${wakes + if (seen.last >= NOTES) 1 else 0},
            "findStrip":$findStrip,"wayOn":$wayOn,"placeProblem":"$placeProblem","enlarged":${if (enlarged.isEmpty()) "null" else """{"part":"$enlarged","label":"Whole page"}"""},
            "noteOffer":${offered?.takeIf { it in marks && it.page in seen }?.let { """{"page":${seen.indexOf(it.page)},"label":"Add a note","rest":8000,"mark":${row(it)}}""" }},"spoken":{"count":${spoken.first},"text":"${spoken.second}"},
            "highlightColors":[{"value":"yellow","label":"Yellow highlight"},{"value":"green","label":"Green highlight"},{"value":"blue","label":"Blue highlight"},
                {"value":"pink","label":"Pink highlight"}]}"""
    }

    /** Its share stands apart, behind a chapter. */
    private fun returnName(): String {
        val before = jumps.lastOrNull() ?: return """"returnLabel":"","returnStart":"","returnEnd":"""""
        val label = "Back to ${nameOf(before)}"
        val end = if (titleAt(before).isEmpty()) "" else " ${percent(before)}"
        return """"returnLabel":"$label","returnStart":"${label.removeSuffix(end)}","returnEnd":"$end""""
    }

    private fun selection(box: String): String {
        val mark = marks.firstOrNull { it.key == opened }
        return when {
            selected != null -> """{"kind":"words","bookId":"${open.id}","title":"${nameOf(page)}","text":"$selected","box":$box,"noteLabel":"Note","problemText":"$problem"}"""
            mark != null -> """{"kind":"highlight","bookId":"${open.id}","key":"${mark.key}","markId":"${mark.id}","title":"${nameOf(mark.page)}","color":"${mark.color}",
                "note":"${mark.note}","text":"${mark.text}","box":$box,"noteLabel":"${noteText(mark)}","removable":true}"""
            else -> "null"
        }
    }

    override fun problemOn(context: Context) = browser

    @Composable
    override fun Pages(model: BookReaderModel, modifier: Modifier) {
        val density = LocalDensity.current.density
        LaunchedEffect(Unit) { model.hear("""{"type":"ready"}""", engine) }
        Box(
            modifier.clipToBounds().clearAndSetSemantics {}.onSizeChanged {
                val now = it.width / density to it.height / density
                if (now != size) change { size = now }
            },
        ) {
            val (sheet, ink) = when (model.book.view.paper) {
                "warm" -> Color(0xFFF6E6C8) to Color.Black
                "inverted" -> Color.Black to Color.White
                else -> Color.White to Color.Black
            }
            for (page in model.book.pages) {
                val place = Modifier.offset(page.left.dp, page.top.dp).size(page.width.dp, page.height.dp)
                Column(place.background(sheet).padding(40.dp, 56.dp), Arrangement.spacedBy(12.dp)) {
                    for (paragraph in page.text.split('\n')) Text(paragraph, TextRole.Body, color = ink)
                }
            }
        }
    }

    /** The [app] with these pages in place of the browser view. */
    @Composable
    fun Content(app: TestApp) = CompositionLocalProvider(LocalBookDrawing provides this) { app.Content() }

    /** It begins at a [page], unless it is a heading alone, and stands so many levels in. */
    private class Chapter(val title: String, val page: Int?, val level: Int)

    companion object {
        const val COUNT = 40
        const val SERIES = "The Harbour"
        const val NO_MARKS = "No bookmarks yet. While you read, press the ribbon in the upper bar, or select words to highlight them."
        const val NOT_NAMED = "No book has these words in its title, its series or the names of its authors."
        const val TOO_COMMON = "These words stand in too many places. Add a rarer one."

        /** The page where the notes stand. */
        const val NOTES = 39
        private val LAMPS = listOf(3, 13, 22, 27)
        private val CHAPTERS = listOf(
            Chapter("Part One", null, 0), Chapter("Before the Storm", 1, 1), Chapter("The Road North", 8, 1),
            Chapter("What the Ferryman Said about the Lamp on the Outer Mole", 15, 2), Chapter("The Bridge", 20, 1), Chapter("Part Two", null, 0),
            Chapter("A Letter from the Office", 28, 1), Chapter("Notes", NOTES, 0),
        )
        private val PARAGRAPHS = listOf(
            "The keeper went up at four, when the glass had fallen and the lamp had to be lit before the first boat.",
            "Nobody on the quay had seen the ferry. It was late, as it was every day in January, and the harbour office had stopped writing down by how much.",
            "“You can hear her,” said Ove, “if you do not listen for her.”",
            "He put the kettle back on the stove and looked at the road, where the snow lay in long ridges from the north.",
            "There were nine letters on the table. Eight of them were about the lamp, and the ninth was older than the lighthouse.",
        )
        private const val CHOICES = """"pages":[{"value":"fitting","label":"Two where they fit"},{"value":"one","label":"One page"},{"value":"two","label":"Two pages"},
            {"value":"scroll","label":"Scroll"}],"margins":[{"value":"narrow","label":"Narrow"},{"value":"normal","label":"Normal"},{"value":"wide","label":"Wide"}],
            "typeface":[{"value":"printed","label":"As printed"},{"value":"sans","label":"Sans-serif"},{"value":"serif","label":"Serif"},{"value":"readable","label":"Easy to read"}],
            "lines":[{"value":"printed","label":"As printed"},{"value":"wide","label":"Wide"},{"value":"wider","label":"Wider"}],
            "paper":[{"value":"printed","label":"As printed"},{"value":"warm","label":"Warm"},{"value":"dimmed","label":"Dimmed"},{"value":"inverted","label":"Inverted"}]"""
        private const val NOTE = """[[{"text":"The account was first printed in "},{"text":"The Harbour Almanac","italic":true},{"text":" for 1911, and "},
            {"text":"not","bold":true},{"text":" in the year that the title page names."}],
            [{"text":"See also the letter of the 4"},{"text":"th","raised":true},{"text":" of March."}]]"""
    }
}
