package app.baander.reading

import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.RectF
import android.graphics.Typeface
import app.baander.FakeCore
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.client.ClientFailure
import app.baander.core.json
import java.io.ByteArrayOutputStream
import kotlin.math.abs
import kotlin.math.roundToInt
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.boolean
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

/**
 * Invented magazines and newspapers, and the reader of the client core with as much of its geometry as a picture of a page
 * needs: "Harbour Weekly" has issues of two years, of which one was begun, "Garden Almanac" is one file without an issue,
 * and "Comet Comics" was read. [addTales] adds "Sample Tales", which are read from right to left.
 */
class SampleReading(private val core: FakeCore) {
    class Issue(
        val id: String, val title: String, val name: String, val caption: String, val year: String, val hue: Float, val isComic: Boolean = false,
        /** The name of the story in a comic. */
        val story: String? = null,
    )

    /** Those of "Harbour Weekly", the newest first. */
    val harbour = listOf(
        harbour(1, "7 January 2027"), harbour(53, "31 December 2026"), harbour(52, "24 December 2026"),
        harbour(51, "17 December 2026"), harbour(50, "10 December 2026"),
    )
    private val garden = Issue("garden", "Garden Almanac", "Garden Almanac", "", "", 110f)
    private val comet = Issue("comet-3", "Comet Comics", "No. 3, 2026", "", "2026", 5f, isComic = true)

    /** Comics, the newest first. The last one has no number. */
    val tales = listOf(tale(3, "The Ferry That Would Not Leave Before Noon"), tale(2, "A Quiet Day"), tale(1, "")) +
        LATE_TALE.let { Issue("tales-0", "Sample Tales", it, "", "", 280f, isComic = true, story = it) }
    private var issues = harbour + garden + comet

    /** The titles that are read from right to left, and what the member has chosen instead. */
    val rightToLeft = mutableSetOf("sample")
    val directions = mutableMapOf<String, String>()

    /** The titles that the member loves, and how they look at the issues of all titles. */
    val loved = mutableSetOf<String>()
    private val orders = mutableMapOf("magazine" to "newest", "comic" to "oldest")
    var unreadOnly = false

    /** The page of each issue that somebody has begun. */
    val pages = mutableMapOf("harbour-53" to 12, "garden" to 3)
    val read = mutableSetOf("harbour-52", "comet-3")

    /** Why an issue cannot be opened, by its id. */
    val problems = mutableMapOf<String, String>()

    /** The pages that could not be loaded. */
    val failed = mutableSetOf<Int>()

    /** The pages that the server has yet to draw, and whether it has their small pictures. */
    val undrawn = mutableMapOf<Int, Boolean>()

    /** The notes of the bookmarks, by the page and the issue. */
    val bookmarks = mutableMapOf(
        "harbour-53" to sortedMapOf(9 to "", 48 to NOTE), "harbour-52" to sortedMapOf(7 to ""), "garden" to sortedMapOf(2 to "Ask Ove about the pear tree"),
    )

    /** A highlight over some words of a headline, or over [lines] of a column when there are any. */
    class Highlight(
        val issue: String, val id: String, val page: Int, var color: String, val words: IntRange, var note: String, val lines: IntRange? = null,
    )

    val highlights = mutableListOf<Highlight>()

    /** The words of a headline that are selected. */
    class Selected(val page: Int, val words: IntRange, val isMoving: Boolean, val byFinger: Boolean)

    private var selected: Selected? = null
    private var openHighlight: String? = null
    private var cursor: Int? = null
    private var barAsked = 0

    /** Why the selected words cannot be highlighted. */
    var problem = ""
    private var spoken = 0 to ""
    private var notice = 0 to ""

    /** Why the server changes no bookmark. */
    var refusal: String? = null

    /** When the server heard of the member's page last. The clock of a test begins in 1970. */
    var updatedAt = "1970-01-01T00:00:00+00:00"

    // The open reader.
    private var open: JsonObject? = null
    private val openIssue get() = issues.first { it.id == open?.text("issueId") }
    private val isMirrored get() = openIssue.isMirrored
    private val Issue.isMirrored get() = directions[publicationOf(this)]?.let { it == "rightToLeft" } ?: (publicationOf(this) in rightToLeft)
    private var width = 0f
    private var height = 0f
    var page = 1
    private var zoom = 1.0

    /** How long the controls stay, in milliseconds. */
    var controlsRest = 3_000

    /** The page with finds that somebody has stepped to, and how often the controls had a reason to come back. */
    private var chosenFind: Int? = null
    private var wakes = 0

    /** The page whose new bookmark offers a note. */
    private var offeredPage: Int? = null

    /** Whether the words are read in the place of the pages, in which size, and the pages that have none. */
    private var isAsText = false
    private var textSize = 100
    val wordless = mutableSetOf<Int>()

    /** The window over the strip of pages that scroll, and how often the core has moved it. */
    private var scrollTop = 0f
    private var timesMoved = 1
    var placeProblem = ""
    val searchedBefore = mutableListOf("harbour", "the ferry quay")

    /** How wide each page is by its height. */
    var aspect = A4

    /** The pages before each jump. */
    private val jumps = mutableListOf<Int>()

    /** How the pages of every issue look, and which part of the panel was open last. */
    val view = mutableMapOf("layout" to "automatic", "fit" to "page", "paper" to "printed", "panel" to "pages")
    private var shifted = false
    private var settles = false
    private var taps = 0
    private var turned = false

    /** What was looked for in the open issue, and whether its answer does not come. */
    var words = ""
        private set
    var hasText = true

    /** What the words of the issues are in. Nobody has to know it. */
    var language = "en"

    /** Without a search every issue is as poor in words as a comic. */
    var offersSearch = true
    var isSearchBroken = false

    private fun harbour(number: Int, day: String) = Issue("harbour-$number", "Harbour Weekly", day, "No. $number", day.takeLast(4), 200f)
    private fun tale(number: Int, story: String) =
        Issue("tales-$number", "Sample Tales", "No. $number, 2019", story, "2019", 260f + 20 * number, isComic = true, story = story.ifEmpty { null })

    /** The member has begun the second one, and its bookmarks are on two pages that stand together. */
    fun addTales(page: Int = 12) {
        issues = tales + issues
        pages["tales-2"] = page
        bookmarks["tales-2"] = sortedMapOf(12 to "", 13 to "")
        for (issue in tales) core.pictures["/fronts/${issue.id}"] = front(issue)
        core.changed()
    }

    fun into(app: TestApp) {
        SampleLibrary.into(app)
        serveLists()
        serveReader()
        serveMarks()
        serveSearches()
        for (issue in issues) core.pictures["/fronts/${issue.id}"] = front(issue)
        for ((issue, marked) in bookmarks) for (page in marked.keys) core.pictures["/api/reading/issues/$issue/pages/$page"] = picture(page)
        core.pageOf = { page, width ->
            val whole = if (issues.any { it.isComic && it.id == open?.text("issueId") }) comicPicture(page) else picture(page)
            if (page !in undrawn) whole else if (width == SMALL) smaller(whole) else null
        }
    }

    private fun serveLists() = with(core) {
        show("library.mediaTypes", """{"value":{"types":["music","movies","tv","ebooks"],"filled":["music","movies","tv","ebooks"]}}""")
        serve("reading.continueReading") { SampleLibrary.list(issues.filter { it.id in pages }.map(::row)) }
        serve("reading.publications") { asked ->
            val titles = titles()
            SampleLibrary.list((if ("lovedFirst" in asked) titles.sortedBy { publicationOf(it) !in loved } else titles).map(::publication))
        }
        serve("reading.issueView") {
            """{"order":"${orders.getValue(it.text("kind"))}","unread":$unreadOnly,"orderChoices":[{"value":"newest","label":"Newest first"},{"value":"oldest","label":"Oldest first"}],"unreadLabel":"Unread only"}"""
        }
        answer("reading.setIssueView") { asked ->
            asked["order"]?.let { orders[asked.text("kind")] = it.jsonPrimitive.content }
            asked["unread"]?.let { unreadOnly = it.jsonPrimitive.boolean }
            changed()
            "null"
        }
        answer("reading.markAllRead") { asked ->
            val unread = issues.filter { publicationOf(it) == asked.text("publicationId") && it.id !in read }.map { it.id }
            read += unread
            changed()
            """{"message":"${unread.size} issues were marked as read","restore":{"publicationId":"${asked.text("publicationId")}","issues":[${unread.joinToString { "\"$it\"" }}]}}"""
        }
        answer("reading.undoAllRead") { asked ->
            val unread = asked.getValue("issues").jsonArray.map { it.jsonPrimitive.content }
            read -= unread.toSet()
            changed()
            """{"message":"${unread.size} issues are unread again"}"""
        }
        answer("favorites.set") { asked ->
            val isLoved = asked.text("favorite") == "true"
            if (isLoved) loved += asked.text("publicId") else loved -= asked.text("publicId")
            changed()
            """{"favorite":$isLoved,"message":"${if (isLoved) "Added to Favorites." else "Removed from Favorites."}"}"""
        }
        serve("reading.publication") { asked -> SampleLibrary.value(publication(issues.first { publicationOf(it) == asked.text("publicationId") })) }
        serve("reading.issuesByYear") { asked ->
            val unread = asked.text("unread") == "true"
            val own = issues.filter { publicationOf(it) == asked.text("publicationId") && !(unread && it.id in read) }
            // Those without a year come last, and first where the oldest do.
            val years = (if (asked.text("order") == "oldest") own.reversed() else own).groupBy { it.year }
            val rows = years.map { (year, issues) -> """{"label":"$year","issues":[${issues.joinToString { row(it) }}]}""" }
            val message = if (own.isNotEmpty()) "" else if (unread) "You have read all issues of this title." else "This title has no issues."
            """{"rows":[${rows.joinToString()}],"total":${own.size},"value":{"message":"$message"}}"""
        }
        serve("reading.begunIssue") { asked ->
            val begun = issues.firstOrNull { publicationOf(it) == asked.text("publicationId") && it.id in pages && it.id !in read }?.takeIf { asked.text("startedCount") != "0" }
            SampleLibrary.value("""{"offer":${begun?.let { """{"issueId":"${it.id}","text":"Continue ${it.name}, page ${pages[it.id]}"}""" }}}""")
        }
        serve("reading.issue") { asked -> SampleLibrary.value(row(issues.first { it.id == asked.text("issueId") })) }
        answer("reading.setRead") { asked ->
            val id = asked.text("issueId")
            pages.remove(id)
            if (asked.text("read") == "true") read += id else read -= id
            changed()
            "null"
        }
    }

    /** Whether the further parts of a list have not come from the server yet. */
    var isWaitingForMore = false
        set(value) {
            field = value
            core.changed()
        }

    /** "Harbour Weekly" with 250 issues, of which the core reads a hundred at a time. */
    fun serveManyIssues() = core.serve("reading.issuesByYear") { asked ->
        val parts = asked["parts"]?.jsonPrimitive?.int ?: 1
        val shown = if (isWaitingForMore) 100 else minOf(100 * parts, 250)
        val issues = (0..<shown).joinToString { """{"publicId":"harbour-53","name":"Issue $it","publication":{"publicId":"harbour","title":"Harbour Weekly"}}""" }
        """{"rows":[{"label":"2026","issues":[$issues]}],"total":250,"complete":${shown == 250},"loadingMore":${isWaitingForMore && parts > 1}}"""
    }

    private fun serveReader() = with(core) {
        serve("reading.reader") { asked ->
            val issue = issues.first { it.id == asked.text("issueId") }
            if (asked != open) {
                open = asked
                showPage(asked["page"]?.jsonPrimitive?.int ?: pages[issue.id] ?: 1)
                words = asked["q"]?.jsonPrimitive?.content.orEmpty()
                chosenFind = null
                offeredPage = null
                isAsText = false
                turned = false
                jumps.clear()
            }
            state(issue)
        }
        fun act(name: String, change: (JsonObject) -> Unit) = answer("reading.$name") {
            change(it)
            changed()
            "null"
        }
        act("resize") {
            width = it.text("width").toFloat()
            height = it.text("height").toFloat()
            settles = false
            showPage(page)
        }
        act("turn") { turn(it.text("step").toInt()) }
        serveWords()
        answer("reading.nameStep") {
            val pages = spreads()[it.text("step").toInt() - 1]
            """{"page":${pages.first()},"pageText":"${pages.joinToString("–")}","shownText":"${if (pages.size == 1) "Page ${pages[0]}" else "Pages ${pages[0]} and ${pages[1]}"} of $COUNT"}"""
        }
        answer("reader.gestures") { asked ->
            val corner = if (asked.getValue("twoPages").jsonPrimitive.boolean) """,{"hand":"Tap the upper corner of a page","effect":"Bookmark it"}""" else ""
            """{"title":"Reading by touch","rows":[{"hand":"Swipe","effect":"Turn the page"},{"hand":"Double tap on a column","effect":"Fit it to the window, and go back"}$corner]}"""
        }
        act("marksSight") {}
        act("goTo") {
            val wanted = (it["step"]?.jsonPrimitive?.int?.let { step -> spreads()[step - 1].first() } ?: it.text("page").toInt()).coerceIn(1, COUNT)
            if (it["jump"]?.jsonPrimitive?.content == "false") {
                turned = turned || wanted != page
            } else if (wanted !in inSight()) {
                jumps += page
                turned = false
            }
            if (wanted !in inSight()) endSelecting()
            showPage(wanted)
            settles = false
        }
        act("goBack") {
            showPage(jumps.removeLastOrNull() ?: page)
            turned = false
        }
        act("setView") {
            for ((name, value) in it) view[name] = value.jsonPrimitive.content
            if ("layout" in it) showPage(page)
        }
        act("scrolled") { scrollTo(it.text("top").toFloat()) }
        act("readAsText") { isAsText = it.text("on") == "true" }
        answer("books.setView") {
            textSize = it.text("size").toInt()
            changed()
            "null"
        }
        act("endNoteOffer") { offeredPage = null }
        act("goToFind") { goToFind(it.text("page").toInt()) }
        answer("reading.stepFind") { """{"stepped":${stepFind(it.text("step").toInt())}}""" }
        answer("reading.enterSearch") { asked ->
            val isStep = words.isNotEmpty() && asked.text("q") == words && stepFind(1)
            if (!isStep) find(asked.text("q"))
            """{"stepped":$isStep}"""
        }
        act("findSelected") {
            find(selected?.let { now -> textOf(now.page, now.words) }.orEmpty())
            endSelecting()
        }
        answer("reading.marksText") { """{"text":"Harbour Weekly, 31 December 2026\n\nPage 9","message":"Copied"}""" }
        act("setDirection") { asked ->
            val title = publicationOf(issues.first { it.id == open?.text("issueId") })
            directions[title] = asked.text("direction")
            settles = false
        }
        act("overviewSight") {}
        answer("reading.press") {
            val by = if (isAsText) pressText(it) else 0f.also { _ -> press(it) }
            changed()
            """{"taken":true,"textBy":$by}"""
        }
        act("shiftPairs") { shifted = !shifted }
        act("retryPage") { failed -= it.text("page").toInt() }
        act("retryShown") { failed -= inSight().toSet() }
        act("touch") {
            if (it.text("phase") != "up") return@act
            if (isAsText) return@act Unit.also { taps++ }
            selected = null
            openHighlight = null
        }
        act("find") { find(it.text("q")) }
        answerMouse()
    }

    private fun press(key: JsonObject) {
        if (key.text("key") == "escape" && selected == null && openHighlight == null && cursor == null) {
            if (isAsText) isAsText = false else zoom = 1.0
            return
        }
        if (!openIssue.isComic && pressWords(key.text("key"), extends = "extends" in key)) return
        when (key.text("key")) {
            "right" -> turn(if (isMirrored) -1 else 1)
            "left" -> turn(if (isMirrored) 1 else -1)
            "pageDown" -> turn(1)
            "pageUp" -> turn(-1)
            "zoomReset" -> zoom = 1.0
        }
    }

    /** By which share of its window the text moves. At its ends the page turns instead. */
    private fun pressText(key: JsonObject): Float = when (key.text("key")) {
        "pageDown" -> if (key.text("atEnd") == "true") 0f.also { turn(1) } else 0.85f
        "escape" -> 0f.also { press(key) }
        "pageUp" -> if (key.text("atStart") == "true") 0f.also { turn(-1) } else -0.85f
        else -> 0f
    }

    private fun find(sought: String) {
        words = sought
        chosenFind = null
        if (words.isNotEmpty() && words !in searchedBefore) searchedBefore.add(0, words)
        core.changed()
    }

    private val foundPages get() = if (hasText && !isSearchBroken && "harbour" in words) listOf(3, 12, 13, 22, 40, 41, 50, 63) else emptyList()

    private fun goToFind(wanted: Int) {
        if (wanted !in inSight()) {
            if (chosenFind == null) jumps += page
            showPage(wanted)
        }
        chosenFind = wanted
        wakes++
    }

    /** All steps of one search are one jump. */
    private fun stepFind(step: Int): Boolean {
        val at = chosenFind?.let { foundPages.indexOf(it) } ?: (foundPages.indexOfFirst { it >= page } - if (step > 0) 1 else 0)
        goToFind(foundPages.getOrNull(at + step) ?: return false)
        core.changed()
        return true
    }

    private val findStrip: String
        get() {
            if (foundPages.isEmpty()) return "null"
            val at = chosenFind?.let { foundPages.indexOf(it) }
            val count = "${foundPages.size} pages"
            return """{"text":"${if (at == null) count else "${at + 1} of $count"}","hasPrevious":${at != 0},"hasNext":${at != foundPages.lastIndex}}"""
        }

    /** What the core does with the words of a headline. */
    private fun FakeCore.serveWords() {
        fun act(name: String, change: (JsonObject) -> Unit) = answer("reading.$name") {
            change(it)
            changed()
            "null"
        }
        act("select") {
            val now = selected ?: return@act
            // Only the way along the line counts here.
            val sheet = json.parseToJsonElement(sheet(listOf(now.page), 0, emptySet())).jsonObject
            val x = (it.text("x").toFloat() - sheet.text("left").toFloat()) / sheet.text("width").toFloat()
            val at = placesOf(now.page).withIndex().minBy { (_, place) -> abs(place.centerX() - x) }.index
            val words = if (it.text("handle") == "end") now.words.first..maxOf(at, now.words.first) else minOf(at, now.words.last)..now.words.last
            selected = Selected(now.page, words, isMoving = it.text("phase") == "down" || it.text("phase") == "move", byFinger = true)
        }
        act("openHighlight") { openHighlight = it.text("key") }
        answer("reading.selectedText") {
            val text = selected?.let { textOf(it.page, it.words) } ?: highlights.first { it.id == openHighlight }.let { textOf(it.page, it.words) }
            """{"text":"$text","message":"Copied"}"""
        }
        answer("reading.highlight") { asked ->
            refusal?.let { throw ClientFailure(it, "server_error", 500) }
            val now = selected ?: throw ClientFailure("No words are selected.", "not_possible")
            val note = asked["note"]?.jsonPrimitive?.content.orEmpty()
            selected = null
            say("Highlighted in ${asked.text("color")}")
            highlight(now.page, asked.text("color"), now.words, note)
            """{"markId":"${highlights.last().id}","page":${now.page},"message":"${if (note.isEmpty()) "" else "The note was saved"}"}"""
        }
        answer("reading.changeMark") { asked ->
            refusal?.let { throw ClientFailure(it, "server_error", 500) }
            val mark = highlights.first { it.id == asked.text("markId") }
            asked["color"]?.let { mark.color = it.jsonPrimitive.content }
            asked["note"]?.let { mark.note = it.jsonPrimitive.content }
            changed()
            """{"page":${mark.page},"message":"${if ("note" in asked) "The note was saved" else ""}"}"""
        }
    }

    /** A highlight over some [words] of the headline or some [lines] of the first column. */
    fun highlight(page: Int, color: String, words: IntRange, note: String = "", lines: IntRange? = null, issue: String = "harbour-53") {
        highlights += Highlight(issue, "highlight-$page-${highlights.size}", page, color, words, note, lines)
        core.changed()
    }

    fun select(page: Int, words: IntRange, isMoving: Boolean = false, byFinger: Boolean = true) {
        selected = Selected(page, words, isMoving, byFinger)
        core.changed()
    }

    private fun say(text: String) {
        spoken = spoken.first + 1 to text
    }

    /** Whether the word cursor or the selection has a use for the [key]. */
    private fun pressWords(key: String, extends: Boolean): Boolean {
        val words = headlineOf(page).split(' ')
        val at = cursor
        when {
            key == "enter" && !hasText -> notice = notice.first + 1 to "No words on this page can be selected so far."
            key == "enter" && at == null -> cursor = 0
            key == "enter" && at != null -> {
                if (selected == null) selected = Selected(page, at..at, isMoving = false, byFinger = false)
                barAsked++
            }
            key == "escape" -> if (selected != null || openHighlight != null) {
                selected = null
                openHighlight = null
            } else {
                cursor = null
            }
            key == "right" && at != null -> {
                val next = (at + 1).coerceAtMost(words.lastIndex)
                cursor = next
                if (extends) selected = Selected(page, (selected?.words?.first ?: at)..next, isMoving = false, byFinger = false)
            }
            else -> return false
        }
        cursor?.let { say(words[it]) }
        return true
    }

    private fun boxOf(place: RectF) = """{"left":${place.left},"top":${place.top},"width":${place.width()},"height":${place.height()}}"""
    private fun boxesOf(mark: Highlight) = mark.lines?.map { lineOf(mark.page, column = 0, it) } ?: listOf(placesOf(mark.page).slice(mark.words).around())

    private fun marksOn(page: Int): String {
        val own = highlights.filter { it.issue == open?.text("issueId") && it.page == page }.joinToString {
            """{"key":"${it.id}","markId":"${it.id}","color":"${it.color}","boxes":[${boxesOf(it).joinToString(transform = ::boxOf)}],"chosen":${it.id == openHighlight},
                "label":"${labelOf(it)}"}"""
        }
        val sought = words.lowercase().split(' ').filter { it.isNotEmpty() }
        val places = placesOf(page)
        val finds = headlineOf(page).split(' ').withIndex().filter { (_, word) -> sought.any { word.lowercase().startsWith(it) } }
            .joinToString { (at, _) -> """{"key":"$page-$at","boxes":[${boxOf(places[at])}]}""" }
        val now = selected?.takeIf { it.page == page }?.let { boxOf(places.slice(it.words).around()) }.orEmpty()
        val cursor = cursor?.takeIf { page == this.page }?.let { boxOf(places[it]) }
        return """"highlights":[$own],"finds":[$finds],"findsChosen":${chosenFind == page},"selected":[$now],"cursor":$cursor"""
    }

    private fun labelOf(page: Int, isMarked: Boolean) = if (isMarked) "Remove the bookmark of page $page" else "Bookmark page $page"

    /** The ribbon of a [page], which opens a note where there is one. Of two pages each has a button, and of one only for that. */
    private fun ribbonOf(page: Int, isPair: Boolean, marked: Set<Int>): String {
        val note = bookmarks[openIssue.id].orEmpty()[page].orEmpty()
        val noted = if (note.isEmpty()) "null" else bookmarkRow(openIssue.id, page, note)
        val label = if (note.isEmpty()) labelOf(page, page in marked) else "Edit the note of page $page"
        return """"bookmarked":${page in marked},"noted":$noted,"ribbonButton":${!isScrolled && (isPair || note.isNotEmpty())},"bookmarkLabel":"$label""""
    }
    private fun labelOf(mark: Highlight) = "${mark.color.replaceFirstChar(Char::uppercase)} highlight, page ${mark.page}, ${textOf(mark.page, mark.words)}"

    private fun selection(): String {
        val now = selected
        val mark = highlights.firstOrNull { it.id == openHighlight }
        return when {
            now != null -> {
                val places = placesOf(now.page).slice(now.words)
                fun end(x: Float) = """{"x":$x,"top":${places.first().top},"height":${places.first().height()}}"""
                """{"kind":"words","page":${now.page},"moving":${now.isMoving},"box":${boxOf(places.around())},"handles":${now.byFinger},
                    "start":${end(places.first().left)},"end":${end(places.last().right)},"count":${places.size},"markId":"","issueId":"","color":"","note":"",
                    "noteLabel":"Note","removable":false,"problemText":"$problem"}"""
            }
            mark != null -> """{"kind":"highlight","page":${mark.page},"moving":false,"box":${boxOf(boxesOf(mark).around())},"handles":false,"start":null,
                "end":null,"count":0,"markId":"${mark.id}","issueId":"${mark.issue}","color":"${mark.color}","note":"${mark.note}",
                "noteLabel":"${if (mark.note.isEmpty()) "Add a note" else "Edit the note"}","removable":true,"problemText":""}"""
            else -> "null"
        }
    }

    private fun serveMarks() = with(core) {
        serve("reading.overview") { asked ->
            val marked = bookmarks[asked.text("issueId")].orEmpty()
            fun row(page: Int): String {
                val label = "Page $page${if (page in marked) ", bookmarked" else ""}"
                return """{"key":"$page","page":$page,"number":"$page","aspect":${if (page == WIDE) 2 * A4 else A4},"shown":${page in inSight()},"bookmarked":${page in marked},
                    "hasNote":${marked[page].orEmpty().isNotEmpty()},"label":"$label","picture":${if (page in failed) 0 else 240},"failed":${page in failed}}"""
            }
            fun beside(page: Int) = """{"key":"beside-$page","page":0}"""
            val isPaired = hasPairs && !isScrolled
            val rows = if (!isPaired) (1..COUNT).map(::row) else spreads().flatMap { pages ->
                if (pages.size == 2) pages.map(::row) else if (pages[0] == 1) listOf(beside(1), row(1)) else listOf(row(pages[0]), beside(pages[0]))
            }
            """{"loading":false,"current":$page,"rightToLeft":$isMirrored,"paired":$isPaired,"pages":[${rows.joinToString()}]}"""
        }
        serve("reading.marks") { asked ->
            val id = asked.text("issueId")
            val rows = bookmarks[id].orEmpty().map { (page, note) -> page to bookmarkRow(id, page, note) } +
                highlights.filter { it.issue == id }.map { it.page to highlight(it, labelOf(it)) }
            marks(rows.sortedBy { it.first }.map { it.second }, NO_MARKS)
        }
        serve("reading.allMarks") { asked ->
            val words = asked.text("q")
            val found = issues.flatMap { issue -> bookmarks[issue.id].orEmpty().filterValues { it.contains(words, ignoreCase = true) }.map { issue to it } }
            val rows = found.map { (issue, bookmark) ->
                val (page, note) = bookmark
                val name = nameOf(issue)
                val picture = if (note.isEmpty()) "/api/reading/issues/${issue.id}/pages/$page" else "/fronts/${issue.id}"
                mark(issue.id, page, note, "$name, page $page", ""","issueName":"$name","language":"$language","coverUrl":"/fronts/${issue.id}","pictureUrl":"$picture"""")
            } + highlights.filter { words in textOf(it.page, it.words) + it.note }.map {
                val name = nameOf(issues.first { issue -> issue.id == it.issue })
                highlight(it, "$name, ${labelOf(it)}", ""","issueName":"$name","language":"$language","coverUrl":"/fronts/${it.issue}","pictureUrl":"/fronts/${it.issue}"""")
            }
            marks(rows, if (words.isEmpty()) NO_MARKS else "No bookmark has these words.")
        }
        fun change(name: String, change: (id: String, page: Int, note: String?) -> String) = answer("reading.$name") { asked ->
            refusal?.let { throw ClientFailure(it, "server_error", 500) }
            val id = asked["markId"]?.jsonPrimitive?.content
            if (id != null) return@answer changeHighlight(name, id)
            change(asked.text("issueId"), asked.text("page").toInt(), asked["note"]?.jsonPrimitive?.content).also { changed() }
        }
        change("setBookmark") { id, page, note ->
            val own = bookmarks.getOrPut(id) { sortedMapOf() }
            val message = when {
                note == null -> "Page $page is bookmarked"
                note.isEmpty() -> "The note was removed"
                else -> "The note was saved"
            }
            own[page] = note ?: own[page].orEmpty()
            if (note == null) offeredPage = page
            """{"page":$page,"message":"$message"}"""
        }
        change("restoreMark") { id, page, note ->
            bookmarks.getOrPut(id) { sortedMapOf() }[page] = note.orEmpty()
            """{"page":$page,"message":"Page $page is bookmarked"}"""
        }
        change("removeMark") { id, page, _ ->
            val note = bookmarks[id]?.remove(page).orEmpty()
            """{"page":$page,"message":"The bookmark of page $page was removed","restore":{"issueId":"$id","page":$page,"note":"$note","restores":true}}"""
        }
    }

    private val removed = mutableListOf<Highlight>()

    private fun changeHighlight(name: String, id: String): String {
        val (from, to) = if (name == "removeMark") highlights to removed else removed to highlights
        val mark = from.first { it.id == id }
        from -= mark
        to += mark
        openHighlight = null
        core.changed()
        return """{"page":${mark.page},"message":"The highlight on page ${mark.page} was removed","restore":{"issueId":"${mark.issue}","page":${mark.page},"markId":"$id"}}"""
    }

    private fun highlight(mark: Highlight, label: String, more: String = "") =
        """{"key":"${mark.id}","markId":"${mark.id}","issueId":"${mark.issue}","page":${mark.page},"openPage":${mark.page},"kind":"highlight","color":"${mark.color}",
            "title":"Page ${mark.page}","note":"${mark.note}","text":"${textOf(mark.page, mark.words)}","label":"$label${if (mark.note.isEmpty()) "" else ", ${mark.note}"}",
            "shown":${mark.issue == open?.text("issueId") && mark.page in inSight()}$more}"""

    /** One without a note has the small picture of its page. */
    private fun bookmarkRow(id: String, page: Int, note: String) =
        mark(id, page, note, "Bookmark, page $page", if (note.isEmpty()) ""","showsPage":true,"aspect":$A4,"picture":240,"failed":false""" else "")

    private fun mark(id: String, page: Int, note: String, label: String, more: String = "") =
        """{"key":"$id/bookmark-$page","markId":"$id-$page","issueId":"$id","page":$page,"openPage":${minOf(page, COUNT)},"kind":"bookmark","title":"Page $page",
            "note":"$note","text":"$note","label":"$label${if (note.isEmpty()) "" else ", $note"}","shown":${id == open?.text("issueId") && page in inSight()}$more}"""

    private fun marks(rows: List<String>, message: String) =
        """{"rows":[${rows.joinToString()}],"total":${rows.size},"value":{"message":"${if (rows.isEmpty()) message else ""}"}}"""

    private fun serveSearches() = with(core) {
        serve("reading.search") { asked ->
            if ("harbour" !in asked.text("q")) return@serve SampleLibrary.value("""{"message":"$NOT_FOUND. Pages that are only pictures are found once the server has read them.","issues":[]}""")
            val found = listOf(harbour[1] to listOf(12, 13, 40), garden to listOf(2))
            val rows = found.joinToString { (issue, pages) -> """{"issue":${row(issue)},"pages":[${pages.joinToString { foundPage(it) }}]}""" }
            SampleLibrary.value("""{"message":"4 pages in 2 issues","issues":[$rows]}""")
        }
        serve("reader.lastSearches") {
            """{"title":"Last searches","words":[${searchedBefore.joinToString { "\"$it\"" }}],"forgetText":"Forget these searches"}"""
        }
        answer("reader.forgetSearches") {
            searchedBefore.clear()
            changed()
            "null"
        }
        serve("reading.readerSearch") {
            val shown = foundPages
            val message = when {
                !hasText -> "No words of this issue can be searched so far."
                isSearchBroken && words.isNotEmpty() -> "The pages could not be searched."
                words.isEmpty() -> ""
                shown.isEmpty() -> "$NOT_FOUND so far."
                else -> "${shown.size} pages"
            }
            """{"searchable":$hasText,"words":"$words","loading":false,"failed":${isSearchBroken && words.isNotEmpty()},"message":"$message",
                "pages":[${shown.joinToString { foundPage(it, isShown = it in inSight()) }}]}"""
        }
        serve("search.reading") { asked ->
            val words = asked.text("q")
            val titles = titles().filter { it.title.contains(words.substringBefore(' '), ignoreCase = true) }
            val named = harbour.filter { ' ' in words && it.name.contains(words.substringAfter(' ')) }
            val message = when {
                named.isNotEmpty() -> ""
                titles.isEmpty() -> "No titles or issues for “$words”."
                else -> "Add a date, a week, a number or the name of a story to find an issue."
            }
            SampleLibrary.value("""{"titles":[${titles.joinToString { publication(it) }}],"issues":[${named.joinToString { row(it) }}],"message":"$message"}""")
        }
    }

    private fun foundPage(page: Int, isShown: Boolean = false): String {
        val (before, match, after) = PASSAGES[page % PASSAGES.size]
        val pieces = listOf(before to false, match to true, after to false).filter { it.first.isNotEmpty() }
        return """{"page":$page,"pageText":"Page $page","shown":$isShown,"line":[${pieces.joinToString { (text, isMatch) -> """{"text":"$text","match":$isMatch}""" }}]}"""
    }

    /** The core counts a tap once it knows that no second one follows. */
    fun tap() {
        taps++
        core.changed()
    }

    /** The core goes to another page by itself, with a movement or without. */
    fun goTo(page: Int, settles: Boolean) {
        showPage(page)
        this.settles = settles
        core.changed()
    }

    fun zoomTo(zoom: Double) {
        this.zoom = zoom
        core.changed()
    }

    private fun turn(step: Int) {
        val all = spreads()
        showPage(all.getOrNull(all.indexOfFirst { page in it } + step)?.first() ?: return)
        offeredPage = null
        chosenFind = null
        endSelecting()
        settles = true
        turned = true
    }

    /** What is selected goes with its page. */
    private fun endSelecting() {
        selected = null
        openHighlight = null
        cursor = null
    }

    private val isScrolled get() = view["layout"] == "scroll"
    private val stripWidth get() = minOf(width, 960f)
    private fun stripTopOf(page: Int) = (page - 1) * (stripWidth / aspect + STRIP_GAP)
    private val scrollRoom get() = maxOf(0f, stripTopOf(COUNT + 1) - STRIP_GAP - height)

    private fun showPage(wanted: Int) {
        page = wanted
        if (!isScrolled) return
        scrollTop = stripTopOf(wanted).coerceAtMost(scrollRoom)
        timesMoved++
    }

    /** The app has moved the window. The page in its middle is the shown one. */
    private fun scrollTo(top: Float) {
        scrollTop = top
        page = (1..COUNT).last { stripTopOf(it) <= top + height / 2 }
        turned = true
    }

    private val hasPairs get() = view["layout"] == "two" || view["layout"] == "automatic" && width >= 880
    private fun inSight() = spreads().first { page in it }

    private fun spreads(): List<List<Int>> = when {
        isScrolled && height > 0 -> {
            val seen = (1..COUNT).filter { stripTopOf(it) < scrollTop + height && stripTopOf(it + 1) - STRIP_GAP > scrollTop }
            (1..<seen.first()).map { listOf(it) } + listOf(seen) + (seen.last() + 1..COUNT).map { listOf(it) }
        }
        !hasPairs -> (1..COUNT).map { listOf(it) }
        shifted -> (1..COUNT).chunked(2)
        else -> listOf(listOf(1)) + (2..COUNT).chunked(2)
    }

    private fun state(issue: Issue): String {
        val zoomText = if (zoom > 1) "${(zoom * 100).roundToInt()}\u00a0%" else ""
        val problem = problems[issue.id]
        if (problem != null) return """{"status":"unreadable","issue":${row(issue)},"message":"$problem","mayRetry":${problem == "File not available"}}"""
        val all = spreads()
        val at = all.indexOfFirst { page in it }
        val shown = all[at]
        val text = if (shown.size == 1 || isScrolled) "Page $page" else "Pages ${shown[0]} and ${shown[1]}"
        val marked = bookmarks[issue.id].orEmpty()
        val signs = shown.filter { it in marked }
        val sign = when (signs.size) {
            0 -> ""
            shown.size -> if (shown.size == 1) ", bookmarked" else ", both bookmarked"
            else -> ", page ${signs[0]} bookmarked"
        }
        val label = labelOf(page, page in marked)
        val own = issues.filter { it.title == issue.title }
        val next = own.getOrNull(own.indexOf(issue) - 1).takeIf { at == all.lastIndex }
        val previous = own.getOrNull(own.indexOf(issue) + 1).takeIf { at == 0 }
        fun turn(isOn: Boolean) =
            """{"step":${if (isOn) 1 else -1},"label":"${if (isOn) "Next" else "Previous"} page","possible":${if (isOn) at < all.lastIndex else at > 0}}"""
        val offersDirection = issue.isComic || issue.isMirrored || publicationOf(issue) in rightToLeft
        fun neighbor(issue: Issue?, words: String) = issue?.let { """{"issueId":"${it.id}","name":"${it.name}","label":"$words: ${it.name}"}""" }
        val sheets = if (width == 0f) emptyList() else if (isScrolled) {
            (shown.first() - 4..shown.last() + 4).filter { it in 1..COUNT }.map { stripSheet(it, if (it in shown) 0 else if (it < shown.first()) -1 else 1, marked.keys) }
        } else (-1..1).mapNotNull { side -> all.getOrNull(at + side)?.let { sheet(it, side, marked.keys) } }
        return """{"status":"reading","issue":${row(issue)},"page":$page,"pageText":"${if (shown.size == 1 || isScrolled) "$page" else shown.joinToString("–")}","pageCount":$COUNT,"step":${if (isScrolled) page else at + 1},"stepCount":${if (isScrolled) COUNT else all.size},"shownText":"$text of $COUNT$sign","before":${at > 0},"after":${at < all.lastIndex},"turned":$turned,
            "bookmark":{"page":$page,"set":${page in marked},"note":"${marked[page].orEmpty()}","label":"$label","pending":false},
            "returnPage":${jumps.lastOrNull() ?: 0},"returnLabel":"${jumps.lastOrNull()?.let { "Back to page $it" }.orEmpty()}",
            "direction":"${if (issue.isMirrored) "rightToLeft" else "leftToRight"}","rightToLeft":${issue.isMirrored},
            "leftTurn":${turn(isOn = issue.isMirrored)},"rightTurn":${turn(isOn = !issue.isMirrored)},"offersSearch":${offersSearch && !issue.isComic},
            "titleEnd":${if (at == all.lastIndex && own.first() == issue) """{"text":"This is the newest issue.","label":"All issues","publicationId":"${publicationOf(issue)}"}""" else "null"},
            "findStrip":$findStrip,"noteOffer":${offeredPage?.let { """{"page":$it,"label":"Add a note","rest":8000}""" }},"placeProblem":"$placeProblem","wakes":${wakes + if (at == all.lastIndex) 1 else 0},
            "offersText":${hasText && !issue.isComic},"text":${if (isAsText) textOf(shown) else "null"},"scroll":${if (isScrolled) strip() else "null"},
            "nextIssue":${neighbor(next, "Next issue")},"previousIssue":${neighbor(previous, "Previous issue")},
            ${view.entries.joinToString { (name, value) -> """"$name":"$value"""" }},"viewChoices":{$VIEW_CHOICES${if (isScrolled || isAsText) "" else FIT_CHOICES}${if (offersDirection) DIRECTIONS else ""}},
            "viewHeadings":{"layout":"Pages","direction":"Reading direction of this title","fit":"${listOf("Size", zoomText).filter { it.isNotEmpty() }.joinToString()}","paper":"Paper"},"noteLimit":2000,
            "twoPages":$hasPairs,"shifted":$shifted,"fitsWidth":${view["fit"] == "width"},"zoom":$zoom,"zoomText":"$zoomText","movable":${zoom > 1},"settles":$settles,"taps":$taps,
            "selection":${selection()},"wordCursor":${cursor != null},"barAsked":$barAsked,"spoken":{"count":${spoken.first},"text":"${spoken.second}"},
            "notice":{"count":${notice.first},"text":"${notice.second}"},"highlightColors":$COLORS,
            "controlsRest":$controlsRest,"sheets":[${sheets.joinToString()}]}"""
    }

    /** All pages one below the other, and where the window has to be. */
    private fun strip() = """{"width":$width,"height":${stripTopOf(COUNT + 1) - STRIP_GAP},"top":$scrollTop,"left":0,"orders":$timesMoved}"""

    private fun stripSheet(page: Int, side: Int, marked: Set<Int>): String {
        val words = if (side == 0 && !openIssue.isComic) ""","text":"${headlineOf(page)}. $WORDS"""" else ""
        return """{"key":"$page","side":$side,"offset":0,"left":${(width - stripWidth) / 2},"top":${stripTopOf(page)},"width":$stripWidth,"height":${stripWidth / aspect},
            "pages":[{"page":$page,"left":0,"width":$stripWidth,"picture":1600,"bookmarked":${page in marked},${marksOn(page)}$words}]}"""
    }

    /** The words of the shown pages as paragraphs. */
    private fun textOf(shown: List<Int>): String {
        val pages = shown.joinToString { page ->
            // What was searched for is found once, far down on the page.
            fun pieces(text: String, isFound: Boolean): String {
                val at = if (isFound && words.isNotEmpty() && page in foundPages) text.indexOf(words, ignoreCase = true) else -1
                if (at < 0) return """{"text":"$text"}"""
                return """{"text":"${text.take(at)}"},{"text":"${text.substring(at, at + words.length)}","match":true},{"text":"${text.drop(at + words.length)}"}"""
            }
            val paragraphs = if (page in wordless) emptyList() else {
                listOf("""{"headline":true,"pieces":[${pieces("${headlineOf(page)}.", false)}]}""") + List(12) { """{"pieces":[${pieces("$WORDS.", it == FOUND_IN)}]}""" }
            }
            """{"page":$page,"title":"Page $page","paragraphs":[${paragraphs.joinToString()}],"message":"","findsChosen":${chosenFind == page}}"""
        }
        val sizes = """"sizeHeading":"Text size, $textSize\u00a0%","sizeSteps":[{"size":110,"label":"Larger","possible":true},{"size":90,"label":"Smaller","possible":true},
            {"size":100,"label":"Back to 100 %","possible":${textSize != 100}}]"""
        return """{$sizes,"size":${18 * textSize / 100f},"pages":[$pages],"message":"${if (wordless.containsAll(shown)) "This page has no words." else ""}"}"""
    }

    private fun sheet(pages: List<Int>, side: Int, marked: Set<Int>): String {
        val ratio = pages.size * aspect
        val wide = (if (view["fit"] == "width") width else minOf(width, height * ratio)) * zoom.toFloat()
        val high = wide / ratio
        val each = wide / pages.size
        fun problem(text: String, retry: String) = ""","problemText":"$text","mayRetry":true,"retryLabel":"$retry""""
        // Two pages that failed together say so once.
        val isPairLost = pages.size > 1 && failed.containsAll(pages)
        val lost = if (isPairLost) problem("These pages could not be loaded.", "Retry pages ${pages.joinToString(" and ")}") else ""
        val drawn = pages.withIndex().joinToString { (index, page) ->
            val picture = when {
                isPairLost -> ""
                page in failed -> problem("This page could not be loaded.", "Retry page $page")
                page !in undrawn -> ""","picture":1600"""
                undrawn.getValue(page) -> ""","smallPicture":$SMALL"""
                side == 0 -> ""","waitingText":"Drawing page $page…""""
                else -> ""
            }
            val words = if (side == 0 && !openIssue.isComic) ""","text":"${headlineOf(page)}. $WORDS"""" else ""
            val place = if (isMirrored) pages.lastIndex - index else index
            """{"page":$page,"left":${place * each},"width":$each,${ribbonOf(page, pages.size > 1, marked)},"ribbonAtLeft":${pages.size > 1 && place == 0},${marksOn(page)}$picture$words}"""
        }
        return """{"key":"${pages.joinToString("-")}","side":$side,"offset":${(if (isMirrored) -side else side) * (width + 16)},"left":${(width - wide) / 2},"top":${maxOf(0f, (height - high) / 2)},
            "width":$wide,"height":$high,"pages":[$drawn]$lost}"""
    }

    /** Each title by the newest of its issues. */
    private fun titles() = issues.filter { it == tales.first() } + listOf(comet, garden, harbour.first())

    private fun publicationOf(issue: Issue) = issue.title.substringBefore(' ').lowercase()

    private fun publication(newest: Issue): String {
        val own = issues.filter { it.title == newest.title }
        val unread = own.count { it.id !in read }
        return """{"publicId":"${publicationOf(newest)}","title":"${newest.title}","kind":"${kindOf(newest)}","latestIssue":${row(newest)},"newestLine":"${lineOf(newest)}",
            "countsText":"${if (own.size == 1) "1 issue" else "${own.size} issues"}${if (unread > 0) ", $unread unread" else ""}",
            "favorite":${publicationOf(newest) in loved},"startedCount":${own.count { it.id in pages }},"readAll":${if (unread == 0) null else readAll(unread, own.count { it.id in pages })},
            "unreadText":"${if (own.size > 1 && unread > 0) "$unread unread" else ""}","isRead":${unread == 0},"opensIssueId":"${if (own.size == 1) newest.id else ""}"}"""
    }

    private fun readAll(unread: Int, begun: Int) = """{"label":"Mark all as read","title":"Mark $unread issues as read?",
        "message":"${if (begun == 0) "" else "You lose your place in $begun of them."}","confirm":"Mark as read"}"""

    private fun nameOf(issue: Issue) = listOf(issue.title, lineOf(issue)).filter { it.isNotEmpty() }.joinToString()
    private fun kindOf(issue: Issue) = if (issue.isComic) "comic" else "magazine"
    private fun lineOf(issue: Issue) = issue.name.takeIf { it != issue.title }.orEmpty()

    private fun row(issue: Issue): String {
        val page = pages[issue.id]
        val isRead = issue.id in read
        val progress = page?.let { "Page $it of $COUNT" }.orEmpty()
        val marks = listOfNotNull(
            """{"label":"Mark as read","read":true}""".takeIf { !isRead },
            """{"label":"Mark as unread","read":false}""".takeIf { isRead || page != null },
        )
        val designation = listOf(lineOf(issue), issue.caption).filter { it.isNotEmpty() }.joinToString(" · ")
        val story = issue.story?.let { "\"$it\"" }
        return """{"publicId":"${issue.id}","kind":"${kindOf(issue)}","designation":{"name":$story},"publication":{"publicId":"${publicationOf(issue)}","title":"${issue.title}"},"coverUrl":"/fronts/${issue.id}",
            "name":"${issue.name}","caption":"${issue.caption}","issueLine":"${lineOf(issue)}",
            "designationLine":"$designation","storyLine":"${if (issue.isComic) designation else lineOf(issue)}","fullName":"${nameOf(issue)}","language":"${if (issue.isComic) "" else language}",
            "progressText":"$progress","problemText":"${problems[issue.id].orEmpty()}","isRead":$isRead,"openText":"${if (page != null) "Continue" else if (isRead) "Read again" else "Read"}",
            "factsLine":"${listOf(issue.caption, "$COUNT pages", progress).filter { it.isNotEmpty() }.joinToString(" · ")}","readMarks":[${marks.joinToString()}],
            "reading":{"page":$page,"updatedAt":"$updatedAt"}}"""
    }

    companion object {
        const val COUNT = 64
        private const val STRIP_GAP = 8f

        /** The width of a small picture. */
        private const val SMALL = 240
        private const val A4 = 210f / 297
        const val NOT_FOUND = "No page has these words"
        const val NO_MARKS = "No bookmarks yet. While you read, press the ribbon in the upper bar, or select words to highlight them."
        const val LATE_TALE = "The Winter Special in Which the Lighthouse Goes for a Walk and Is Late for the Last Boat of the Year"
        const val NOTE = "Show Ghita the new reading room before we go to the harbour in the spring, and bring the old photographs of the ferry quay along"

        private const val COLORS = """[{"value":"yellow","label":"Yellow highlight"},{"value":"green","label":"Green highlight"},{"value":"blue","label":"Blue highlight"},
            {"value":"pink","label":"Pink highlight"}]"""

        /** A page that is as wide as two. */
        private const val WIDE = 15
        private const val DIRECTIONS =
            ""","direction":[{"value":"leftToRight","label":"Left to right"},{"value":"rightToLeft","label":"Right to left"}]"""
        private const val VIEW_CHOICES = """"layout":[{"value":"automatic","label":"Two where they fit"},{"value":"one","label":"One page"},{"value":"two","label":"Two pages"},
            {"value":"scroll","label":"Scroll"}],"paper":[{"value":"printed","label":"As printed"},{"value":"warm","label":"Warm"},{"value":"dimmed","label":"Dimmed"},{"value":"inverted","label":"Inverted, photos too"}]"""

        private const val FIT_CHOICES = ""","fit":[{"value":"page","label":"Fit page"},{"value":"width","label":"Fit width"}]"""

        /** The texts around a word that was found, one of them with what would be markup elsewhere. */
        private val PASSAGES = listOf(
            Triple("…after a winter of repairs. The old ", "harbour", " library opens its reading room again, and the first guests find new lamps and a view of the ferry quay…"),
            Triple("…says the new ", "harbourmaster", ", who counts the masts <b>every</b> morning before the ferry leaves…"),
            Triple("", "Harbour", " news: the lighthouse is painted, and the mail boat sails at noon on weekdays…"),
        )
        /** The paragraph that has the words of a search, when a page is read as text. */
        const val FOUND_IN = 8

        const val WORDS = "The harbour library opens its reading room again after a winter of repairs and volunteers carried every shelf back by hand while the town band played on the quay"

        private fun JsonObject.text(name: String) = getValue(name).jsonPrimitive.content

        /** What a page is about, in a few invented words. */
        fun headlineOf(page: Int) = WORDS.split(' ').let { words -> (0..4).joinToString(" ") { words[(page * 5 + it) % words.size] } }

        /** The words of a headline that stand at these places. */
        fun textOf(page: Int, words: IntRange) = headlineOf(page).split(' ').slice(words).joinToString(" ")

        private const val WIDTH = 1000
        private const val HEIGHT = 1414
        private fun topOf(page: Int) = if (page % 3 == 0) 560f else 380f
        private fun shares(left: Float, top: Float, right: Float, bottom: Float) = RectF(left / WIDTH, top / HEIGHT, right / WIDTH, bottom / HEIGHT)
        private fun List<RectF>.around() = reduce { one, other -> RectF(one).apply { union(other) } }

        /** Where the words of a headline stand, in shares of the page. */
        fun placesOf(page: Int): List<RectF> {
            val paint = text(46f, isBold = true)
            val words = headlineOf(page).split(' ')
            return words.indices.map { at ->
                val left = 70f + paint.measureText(words.take(at).joinToString("") { "$it " })
                shares(left, topOf(page) + 40, left + paint.measureText(words[at]), topOf(page) + 94)
            }
        }

        private fun endOf(page: Int, column: Int, line: Int) = 340f + column * 295 - (page * 7 + column * 11 + line * 5) % 6 * 8

        /** The place of a line in the columns, which overlaps those above and below it. */
        private fun lineOf(page: Int, column: Int, line: Int) =
            shares(70f + column * 295, topOf(page) + 117 + line * 24, endOf(page, column, line), topOf(page) + 143 + line * 24)

        private fun paint(hue: Float, saturation: Float, value: Float) =
            Paint(Paint.ANTI_ALIAS_FLAG).apply { color = Color.HSVToColor(floatArrayOf(hue % 360, saturation, value)) }

        private fun text(size: Float, color: Int = Color.rgb(27, 27, 27), isBold: Boolean = false) = Paint(Paint.ANTI_ALIAS_FLAG).apply {
            this.color = color
            textSize = size
            typeface = Typeface.create(Typeface.SERIF, if (isBold) Typeface.BOLD else Typeface.NORMAL)
        }

        private fun jpeg(width: Int, height: Int, draw: (Canvas) -> Unit): ByteArray {
            val picture = Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888)
            draw(Canvas(picture).apply { drawColor(Color.WHITE) })
            return ByteArrayOutputStream().also { picture.compress(Bitmap.CompressFormat.JPEG, 90, it) }.toByteArray()
        }

        private fun smaller(picture: ByteArray): ByteArray {
            val whole = BitmapFactory.decodeByteArray(picture, 0, picture.size)
            return jpeg(SMALL, SMALL * whole.height / whole.width) { it.drawBitmap(whole, null, RectF(0f, 0f, it.width.toFloat(), it.height.toFloat()), Paint(Paint.FILTER_BITMAP_FLAG)) }
        }

        /** The masthead over a disc. */
        private fun front(issue: Issue) = jpeg(420, 594) { canvas ->
            canvas.drawPaint(paint(issue.hue + 130, 0.08f, 0.95f))
            canvas.drawRect(0f, 0f, 420f, 118f, paint(issue.hue, 0.85f, 0.45f))
            canvas.drawText(issue.title, 20f, 76f, text(46f, Color.WHITE, isBold = true))
            canvas.drawCircle(230f, 320f, 118f, paint(issue.id.hashCode().mod(360).toFloat(), 0.6f, 0.8f))
            canvas.drawText("A winter of repairs", 28f, 500f, text(28f, isBold = true))
            canvas.drawText(issue.name, 28f, 536f, text(20f))
        }

        /** A page of the open issue: a picture, a headline and three columns of lines. */
        fun picture(page: Int) = jpeg(WIDTH, HEIGHT) { canvas ->
            val top = topOf(page)
            canvas.drawRect(70f, 70f, 930f, top, paint(page * 47f, 0.25f, 0.85f))
            canvas.drawCircle(640f, 60f + top / 2, 120f, paint(page * 47f + 60, 0.55f, 0.8f))
            canvas.drawText(headlineOf(page), 70f, top + 80, text(46f, isBold = true))
            for (column in 0..2) {
                for (line in 0..<((1414 - 230 - top) / 24).toInt()) {
                    val left = 70f + column * 295
                    canvas.drawRect(left, top + 124 + line * 24, endOf(page, column, line), top + 136 + line * 24, text(16f, Color.rgb(150, 150, 150)))
                }
            }
            canvas.drawText("$page", 900f, 1370f, text(22f, isBold = true))
        }

        /** A page of a comic: three rows of two panels, with its number in those of the middle one. */
        fun comicPicture(page: Int) = jpeg(WIDTH, HEIGHT) { canvas ->
            for (row in 0..2) {
                val top = 60f + row * 430
                val middle = if ((page + row) % 2 == 0) 400f else 600f
                for ((index, sides) in listOf(60f to middle - 10, middle + 10 to 940f).withIndex()) {
                    val (left, right) = sides
                    val hue = page * 47f + row * 30 + index * 90
                    canvas.drawRect(left, top, right, top + 410, paint(hue, 0.35f, 0.9f))
                    canvas.drawCircle((left + right) / 2, top + 260, 100f, paint(hue + 180, 0.6f, 0.45f))
                    canvas.drawOval(left + 30, top + 25, right - 30, top + 125, paint(0f, 0f, 1f))
                    if (row == 1) canvas.drawText("$page", (left + right) / 2, top + 285, text(80f, Color.WHITE, isBold = true).apply { textAlign = Paint.Align.CENTER })
                }
            }
        }
    }
}
