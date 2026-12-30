package app.baander.reading

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import android.graphics.Typeface
import app.baander.FakeCore
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.client.ClientFailure
import java.io.ByteArrayOutputStream
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonPrimitive

/**
 * Invented magazines and newspapers, and the reader of the client core with as much of its geometry as a picture of a page
 * needs: "Harbour Weekly" has issues of two years, of which one was begun, "Garden Almanac" is one file without an issue,
 * and "Comet Comics" was read.
 */
class SampleReading(private val core: FakeCore) {
    class Issue(val id: String, val title: String, val name: String, val caption: String, val year: String, val hue: Float)

    /** Those of "Harbour Weekly", the newest first. */
    val harbour = listOf(
        harbour(1, "7 January 2027"), harbour(53, "31 December 2026"), harbour(52, "24 December 2026"),
        harbour(51, "17 December 2026"), harbour(50, "10 December 2026"),
    )
    private val garden = Issue("garden", "Garden Almanac", "Garden Almanac", "", "", 110f)
    private val comet = Issue("comet-3", "Comet Comics", "No. 3, 2026", "", "2026", 5f)
    private val issues = harbour + garden + comet

    /** The page of each issue that somebody has begun. */
    val pages = mutableMapOf("harbour-53" to 12, "garden" to 3)
    val read = mutableSetOf("harbour-52", "comet-3")

    /** Why an issue cannot be opened, by its id. */
    val problems = mutableMapOf<String, String>()

    /** The pages that could not be loaded. */
    val failed = mutableSetOf<Int>()

    /** The notes of the bookmarks, by the page and the issue. */
    val bookmarks = mutableMapOf(
        "harbour-53" to sortedMapOf(9 to "", 48 to NOTE), "harbour-52" to sortedMapOf(7 to ""), "garden" to sortedMapOf(2 to "Ask Ove about the pear tree"),
    )

    /** Why the server changes no bookmark. */
    var refusal: String? = null

    /** When the server heard of the member's page last. The clock of a test begins in 1970. */
    var updatedAt = "1970-01-01T00:00:00+00:00"

    // The open reader.
    private var open: JsonObject? = null
    private var width = 0f
    private var height = 0f
    var page = 1
    private var zoom = 1.0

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
    var isSearchBroken = false

    private fun harbour(number: Int, day: String) = Issue("harbour-$number", "Harbour Weekly", day, "No. $number", day.takeLast(4), 200f)

    fun into(app: TestApp) {
        SampleLibrary.into(app)
        serveLists()
        serveReader()
        serveMarks()
        serveSearches()
        for (issue in issues) core.pictures["/fronts/${issue.id}"] = front(issue)
        core.pageOf = { picture(it) }
    }

    private fun serveLists() = with(core) {
        show("library.mediaTypes", """{"value":{"types":["music","movies","tv","ebooks"],"filled":["music","movies","tv","ebooks"]}}""")
        serve("reading.continueReading") { SampleLibrary.list(issues.filter { it.id in pages }.map(::row)) }
        serve("reading.publications") { SampleLibrary.list(listOf(comet, garden, harbour.first()).map(::publication)) }
        serve("reading.publication") { asked -> SampleLibrary.value(publication(issues.first { publicationOf(it) == asked.text("publicationId") })) }
        serve("reading.issuesByYear") { asked ->
            val years = issues.filter { publicationOf(it) == asked.text("publicationId") }.groupBy { it.year }
            SampleLibrary.list(years.map { (year, issues) -> """{"label":"$year","issues":[${issues.joinToString { row(it) }}]}""" }, total = years.values.sumOf { it.size })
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
                page = asked["page"]?.jsonPrimitive?.int ?: pages[issue.id] ?: 1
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
        }
        act("turn") { turn(it.text("step").toInt()) }
        act("goTo") {
            val wanted = it.text("page").toInt().coerceIn(1, COUNT)
            if (it["jump"]?.jsonPrimitive?.content == "false") {
                turned = turned || wanted != page
            } else if (wanted !in inSight()) {
                jumps += page
                turned = false
            }
            page = wanted
            settles = false
        }
        act("goBack") {
            page = jumps.removeLastOrNull() ?: page
            turned = false
        }
        act("setView") { for ((name, value) in it) view[name] = value.jsonPrimitive.content }
        act("overviewSight") {}
        act("press") {
            when (it.text("key")) {
                "right", "pageDown" -> turn(1)
                "left", "pageUp" -> turn(-1)
                "zoomReset" -> zoom = 1.0
            }
        }
        act("shiftPairs") { shifted = !shifted }
        act("retryPage") { failed -= it.text("page").toInt() }
        act("touch") {}
        act("find") { words = it.text("q") }
    }

    private fun serveMarks() = with(core) {
        serve("reading.overview") { asked ->
            val marked = bookmarks[asked.text("issueId")].orEmpty()
            val rows = (1..COUNT).joinToString {
                val label = "Page $it${if (it in marked) ", bookmarked" else ""}"
                """{"key":"$it","page":$it,"number":"$it","aspect":${if (it == WIDE) 2 * A4 else A4},"shown":${it in inSight()},"bookmarked":${it in marked},"label":"$label",
                    "picture":${if (it in failed) 0 else 240},"failed":${it in failed}}"""
            }
            """{"loading":false,"current":$page,"pages":[$rows]}"""
        }
        serve("reading.marks") { asked ->
            val id = asked.text("issueId")
            val rows = bookmarks[id].orEmpty().map { (page, note) -> mark(id, page, note, "Bookmark, page $page") }
            marks(rows, "No bookmarks yet. Press Bookmark while you read a page.")
        }
        serve("reading.allMarks") { asked ->
            val words = asked.text("q")
            val found = issues.flatMap { issue -> bookmarks[issue.id].orEmpty().filterValues { it.contains(words, ignoreCase = true) }.map { issue to it } }
            val rows = found.map { (issue, bookmark) ->
                val (page, note) = bookmark
                val name = nameOf(issue)
                mark(issue.id, page, note, "$name, page $page", ""","issueName":"$name","coverUrl":"/fronts/${issue.id}"""")
            }
            marks(rows, if (words.isEmpty()) "No bookmarks yet. Press Bookmark while you read a page." else "No bookmark has these words.")
        }
        fun change(name: String, change: (id: String, page: Int, note: String?) -> String) = answer("reading.$name") { asked ->
            refusal?.let { throw ClientFailure(it, "server_error", 500) }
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
            """{"page":$page,"message":"$message"}"""
        }
        change("removeMark") { id, page, _ ->
            val note = bookmarks[id]?.remove(page).orEmpty()
            """{"page":$page,"message":"The bookmark of page $page was removed","restore":{"issueId":"$id","page":$page,"note":"$note","restores":true}}"""
        }
    }

    private fun mark(id: String, page: Int, note: String, label: String, more: String = "") =
        """{"key":"$id/bookmark-$page","markId":"$id-$page","issueId":"$id","page":$page,"openPage":${minOf(page, COUNT)},"kind":"bookmark","title":"Page $page",
            "note":"$note","text":"$note","label":"$label${if (note.isEmpty()) "" else ", $note"}","shown":${id == open?.text("issueId") && page in inSight()}$more}"""

    private fun marks(rows: List<String>, message: String) =
        """{"rows":[${rows.joinToString()}],"total":${rows.size},"value":{"message":"${if (rows.isEmpty()) message else ""}"}}"""

    private fun serveSearches() = with(core) {
        serve("reading.search") { asked ->
            if ("harbour" !in asked.text("q")) return@serve SampleLibrary.value("""{"message":"$NOT_FOUND Issues without searchable text are never found.","issues":[]}""")
            val found = listOf(harbour[1] to listOf(12, 13, 40), garden to listOf(2))
            val rows = found.joinToString { (issue, pages) -> """{"issue":${row(issue)},"pages":[${pages.joinToString { foundPage(it) }}]}""" }
            SampleLibrary.value("""{"message":"4 pages in 2 issues","issues":[$rows]}""")
        }
        serve("reading.readerSearch") {
            val shown = if (hasText && !isSearchBroken && "harbour" in words) listOf(3, 12, 13, 22, 40, 41, 50, 63) else emptyList()
            val message = when {
                !hasText -> "This issue has no searchable text."
                isSearchBroken && words.isNotEmpty() -> "The pages could not be searched."
                words.isEmpty() -> ""
                shown.isEmpty() -> NOT_FOUND
                else -> "${shown.size} pages"
            }
            """{"searchable":$hasText,"words":"$words","loading":false,"failed":${isSearchBroken && words.isNotEmpty()},"message":"$message",
                "pages":[${shown.joinToString { foundPage(it, isShown = it in inSight()) }}]}"""
        }
        serve("search.reading") { asked ->
            val words = asked.text("q")
            val titles = listOf(comet, garden, harbour.first()).filter { it.title.contains(words.substringBefore(' '), ignoreCase = true) }
            val named = harbour.filter { ' ' in words && it.name.contains(words.substringAfter(' ')) }
            val message = when {
                named.isNotEmpty() -> ""
                titles.isEmpty() -> "No titles or issues for “$words”."
                else -> "Add a date, a week or a number to find an issue."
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

    fun zoomTo(zoom: Double) {
        this.zoom = zoom
        core.changed()
    }

    private fun turn(step: Int) {
        val all = spreads()
        page = all.getOrNull(all.indexOfFirst { page in it } + step)?.first() ?: return
        settles = true
        turned = true
    }

    private val hasPairs get() = view["layout"] == "two" || view["layout"] == "automatic" && width >= 900
    private fun inSight() = spreads().first { page in it }

    private fun spreads(): List<List<Int>> = when {
        !hasPairs -> (1..COUNT).map { listOf(it) }
        shifted -> (1..COUNT).chunked(2)
        else -> listOf(listOf(1)) + (2..COUNT).chunked(2)
    }

    private fun state(issue: Issue): String {
        val problem = problems[issue.id]
        if (problem != null) return """{"status":"unreadable","issue":${row(issue)},"message":"$problem","mayRetry":${problem == "File not available"}}"""
        val all = spreads()
        val at = all.indexOfFirst { page in it }
        val shown = all[at]
        val text = if (shown.size == 1) "Page ${shown[0]}" else "Pages ${shown[0]} and ${shown[1]}"
        val marked = bookmarks[issue.id].orEmpty()
        val signs = shown.filter { it in marked }
        val sign = when (signs.size) {
            0 -> ""
            shown.size -> if (shown.size == 1) ", bookmarked" else ", both bookmarked"
            else -> ", page ${signs[0]} bookmarked"
        }
        val label = if (page in marked) "Remove the bookmark of page $page" else "Bookmark page $page"
        val place = harbour.indexOf(issue)
        val next = harbour.getOrNull(place - 1).takeIf { at == all.lastIndex }
        val previous = harbour.getOrNull(place + 1).takeIf { at == 0 && place >= 0 }
        fun neighbor(issue: Issue?, words: String) = issue?.let { """{"issueId":"${it.id}","name":"${it.name}","label":"$words: ${it.name}"}""" }
        val sheets = if (width == 0f) emptyList() else (-1..1).mapNotNull { side -> all.getOrNull(at + side)?.let { sheet(it, side, marked.keys) } }
        return """{"status":"reading","issue":${row(issue)},"page":$page,"pageCount":$COUNT,"shownText":"$text of $COUNT$sign","before":${at > 0},"after":${at < all.lastIndex},"turned":$turned,
            "bookmark":{"page":$page,"set":${page in marked},"note":"${marked[page].orEmpty()}","label":"$label","pending":false},
            "returnPage":${jumps.lastOrNull() ?: 0},"returnLabel":"${jumps.lastOrNull()?.let { "Back to page $it" }.orEmpty()}",
            "nextIssue":${neighbor(next, "Next issue")},"previousIssue":${neighbor(previous, "Previous issue")},
            ${view.entries.joinToString { (name, value) -> """"$name":"$value"""" }},"viewChoices":$VIEW_CHOICES,"viewHeadings":{"layout":"Pages","fit":"Size","paper":"Paper"},"noteLimit":2000,
            "twoPages":$hasPairs,"shifted":$shifted,"fitsWidth":${view["fit"] == "width"},"zoom":$zoom,"movable":${zoom > 1},"settles":$settles,"taps":$taps,
            "controlsRest":3000,"sheets":[${sheets.joinToString()}]}"""
    }

    private fun sheet(pages: List<Int>, side: Int, marked: Set<Int>): String {
        val ratio = pages.size * A4
        val wide = (if (view["fit"] == "width") width else minOf(width, height * ratio)) * zoom.toFloat()
        val high = wide / ratio
        val each = wide / pages.size
        val drawn = pages.withIndex().joinToString { (index, page) ->
            val problem = if (page in failed) ""","problemText":"This page could not be loaded.","mayRetry":true""" else ""","picture":1600"""
            val words = if (side == 0) ""","text":"${headlineOf(page)}. $WORDS"""" else ""
            """{"page":$page,"left":${index * each},"width":$each,"bookmarked":${page in marked}$problem$words}"""
        }
        return """{"key":"${pages.joinToString("-")}","side":$side,"offset":${side * (width + 16)},"left":${(width - wide) / 2},"top":${maxOf(0f, (height - high) / 2)},
            "width":$wide,"height":$high,"pages":[$drawn]}"""
    }

    private fun publicationOf(issue: Issue) = issue.title.substringBefore(' ').lowercase()

    private fun publication(newest: Issue): String {
        val own = issues.filter { it.title == newest.title }
        val unread = own.count { it.id !in read }
        return """{"publicId":"${publicationOf(newest)}","title":"${newest.title}","latestIssue":${row(newest)},"newestLine":"${lineOf(newest)}",
            "countsText":"${if (own.size == 1) "1 issue" else "${own.size} issues"}${if (unread > 0) ", $unread unread" else ""}",
            "unreadText":"${if (own.size > 1 && unread > 0) "$unread unread" else ""}","isRead":${unread == 0},"opensIssueId":"${if (own.size == 1) newest.id else ""}"}"""
    }

    private fun nameOf(issue: Issue) = listOf(issue.title, lineOf(issue)).filter { it.isNotEmpty() }.joinToString()
    private fun lineOf(issue: Issue) = issue.name.takeIf { it != issue.title }.orEmpty()

    private fun row(issue: Issue): String {
        val page = pages[issue.id]
        val isRead = issue.id in read
        val progress = page?.let { "Page $it of $COUNT" }.orEmpty()
        val marks = listOfNotNull(
            """{"label":"Mark as read","read":true}""".takeIf { !isRead },
            """{"label":"Mark as unread","read":false}""".takeIf { isRead || page != null },
        )
        return """{"publicId":"${issue.id}","publication":{"publicId":"${publicationOf(issue)}","title":"${issue.title}"},"coverUrl":"/fronts/${issue.id}",
            "name":"${issue.name}","caption":"${issue.caption}","issueLine":"${lineOf(issue)}",
            "designationLine":"${listOf(lineOf(issue), issue.caption).filter { it.isNotEmpty() }.joinToString(" · ")}","fullName":"${nameOf(issue)}",
            "progressText":"$progress","problemText":"${problems[issue.id].orEmpty()}","isRead":$isRead,"openText":"${if (page == null) "Open" else "Continue"}",
            "factsLine":"${listOf(issue.caption, "$COUNT pages", progress).filter { it.isNotEmpty() }.joinToString(" · ")}","readMarks":[${marks.joinToString()}],
            "reading":{"page":$page,"updatedAt":"$updatedAt"}}"""
    }

    companion object {
        const val COUNT = 64
        private const val A4 = 210f / 297
        const val NOT_FOUND = "No page has these words."
        const val NOTE = "Show Ghita the new reading room before we go to the harbour in the spring, and bring the old photographs of the ferry quay along"

        /** A page that is as wide as two. */
        private const val WIDE = 15
        private const val VIEW_CHOICES = """{"layout":[{"value":"automatic","label":"Two where they fit"},{"value":"one","label":"One page"},{"value":"two","label":"Two pages"}],
            "fit":[{"value":"page","label":"Fit page"},{"value":"width","label":"Fit width"}],
            "paper":[{"value":"printed","label":"As printed"},{"value":"warm","label":"Warm"},{"value":"dimmed","label":"Dimmed"},{"value":"inverted","label":"Inverted"}]}"""

        /** The texts around a word that was found, one of them with what would be markup elsewhere. */
        private val PASSAGES = listOf(
            Triple("…after a winter of repairs. The old ", "harbour", " library opens its reading room again, and the first guests find new lamps and a view of the ferry quay…"),
            Triple("…says the new ", "harbourmaster", ", who counts the masts <b>every</b> morning before the ferry leaves…"),
            Triple("", "Harbour", " news: the lighthouse is painted, and the mail boat sails at noon on weekdays…"),
        )
        private const val WORDS = "The harbour library opens its reading room again after a winter of repairs and volunteers carried every shelf back by hand while the town band played on the quay"

        private fun JsonObject.text(name: String) = getValue(name).jsonPrimitive.content

        /** What a page is about, in a few invented words. */
        fun headlineOf(page: Int) = WORDS.split(' ').let { words -> (0..4).joinToString(" ") { words[(page * 5 + it) % words.size] } }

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
        fun picture(page: Int) = jpeg(1000, 1414) { canvas ->
            val top = if (page % 3 == 0) 560f else 380f
            canvas.drawRect(70f, 70f, 930f, top, paint(page * 47f, 0.25f, 0.85f))
            canvas.drawCircle(640f, 60f + top / 2, 120f, paint(page * 47f + 60, 0.55f, 0.8f))
            canvas.drawText(headlineOf(page), 70f, top + 80, text(46f, isBold = true))
            for (column in 0..2) {
                for (line in 0..<((1414 - 230 - top) / 24).toInt()) {
                    val left = 70f + column * 295
                    val end = left + 270 - (page * 7 + column * 11 + line * 5) % 6 * 8
                    canvas.drawRect(left, top + 124 + line * 24, end, top + 136 + line * 24, text(16f, Color.rgb(150, 150, 150)))
                }
            }
            canvas.drawText("$page", 900f, 1370f, text(22f, isBold = true))
        }
    }
}
