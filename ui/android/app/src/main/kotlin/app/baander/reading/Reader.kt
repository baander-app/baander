package app.baander.reading

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.unit.IntSize
import app.baander.Page
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.call
import app.baander.core.failing
import app.baander.core.instantOf
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.core.shown
import app.baander.core.watch
import java.io.IOException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

/** The state `reading.reader`: an open issue and where each of its pages in sight stands, in dp. */
@Serializable
data class Reader(
    val status: String = "opening",
    val issue: Item? = null,
    val busy: Boolean = false,
    val message: String = "",
    val mayRetry: Boolean = false,
    val page: Int = 1,
    /** "12", or "12–13" for two pages. */
    val pageText: String = "",
    val pageCount: Int = 1,
    /** Where the slider stands, from 1 on. Two pages beside each other are one step of it. */
    val step: Int = 1,
    val stepCount: Int = 1,
    /** "Pages 2 and 3 of 64" */
    val shownText: String = "",
    /** Pages, sheets and their names keep the order of reading, also in an issue that is read from right to left. */
    val rightToLeft: Boolean = false,
    override val leftTurn: Turn = Turn(),
    override val rightTurn: Turn = Turn(),
    /** Whether there is a page to go on to. */
    val after: Boolean = false,
    /** The issue has words or may get them, as a comic never does. */
    val offersSearch: Boolean = true,
    /** The member has turned to the shown page, and has not only looked at it. */
    val turned: Boolean = false,
    /** The page that the way back after a jump leads to, or 0. "Back to page 12" */
    val returnPage: Int = 0,
    val returnLabel: String = "",
    val bookmark: Bookmark? = null,
    /** The issues of the title beside this one, while its last or its first page is shown. */
    val nextIssue: Neighbor? = null,
    val previousIssue: Neighbor? = null,
    /** On the last page of the newest issue, which nothing follows. */
    val titleEnd: TitleEnd? = null,
    val twoPages: Boolean = false,
    val shifted: Boolean = false,
    /** What is chosen among the [viewChoices]. */
    val layout: String = "",
    val fit: String = "",
    val paper: String = "",
    val direction: String = "",
    val viewChoices: ViewChoices = ViewChoices(),
    val viewHeadings: ViewHeadings = ViewHeadings(),
    /** The part of the panel that was open last on this device, see [PanelTab]. */
    val panel: String = "",
    val zoom: Double = 1.0,
    /** "156 %" while a page is enlarged. No [fit] is the chosen one then, and each of them leads back. */
    val zoomText: String = "",
    /** A page is larger than the window. */
    val movable: Boolean = false,
    /** The last change moves to its place, and is not there at once. */
    val settles: Boolean = false,
    /** Where the window stands in the strip of all pages, for pages that scroll. */
    val scroll: Scroll? = null,
    val sheets: List<Sheet> = emptyList(),
    /** Whether the words can be read in the place of the pages, and those words while they are. */
    val offersText: Boolean = false,
    val text: PagesText? = null,
    val noteOffer: NoteOffer? = null,
    override val findStrip: FindStrip? = null,
    override val placeProblem: String = "",
    override val wakes: Int = 0,
    override val taps: Int = 0,
    override val controlsRest: Long = 3_000,
    override val selection: Selection? = null,
    override val wordCursor: Boolean = false,
    override val barAsked: Int = 0,
    override val spoken: Told = Told(),
    override val notice: Told = Told(),
    override val highlightColors: List<ViewChoice> = emptyList(),
) : OpenPages {
    val isReading get() = status == "reading"

    /** In which the words of the issue are, or nothing where nobody knows. */
    val language get() = issue?.text("language").orEmpty()

    /** The way to the page at one side, for [ReaderModel.turn]. */
    @Serializable
    data class Turn(val step: Int = 0, val label: String = "", val possible: Boolean = false)

    /** All pages one below the other, in dp. When [orders] has grown, the client core wants the window at [top] and [left]. */
    @Serializable
    data class Scroll(val width: Float, val height: Float, val top: Float, val left: Float, val orders: Int)

    /** A page or a sheet whose picture can be missing: why it is, and what the button for another try does, in full. */
    interface Place {
        val problemText: String
        val mayRetry: Boolean
        val retryLabel: String
    }

    /**
     * The pages that stand together. The shown ones have the [side] 0, those before them -1 and those after them 1. Two pages
     * that could both not be loaded have one [problemText] here, and none of their own.
     */
    @Serializable
    data class Sheet(
        val key: String,
        val side: Int,
        val offset: Float,
        val left: Float,
        val top: Float,
        val width: Float,
        val height: Float,
        val pages: List<Page>,
        override val problemText: String = "",
        override val mayRetry: Boolean = false,
        override val retryLabel: String = "",
    ) : Place

    /**
     * One page in its sheet. The server draws it in two widths, and [picture] and [sharpPicture] are 0 for one that is not there.
     * Until the first of them is, the page has a [smallPicture] or after a while a [waitingText], "Drawing page 61…".
     */
    @Serializable
    data class Page(
        val page: Int,
        val left: Float,
        val width: Float,
        val picture: Int = 0,
        val sharpPicture: Int = 0,
        val smallPicture: Int = 0,
        val waitingText: String = "",
        override val problemText: String = "",
        override val mayRetry: Boolean = false,
        override val retryLabel: String = "",
        val text: String = "",
        val bookmarked: Boolean = false,
        /** Its bookmark when that has a note, as a row of the list of marks. */
        val noted: Item? = null,
        /** Whether its corner is a button, and what that does: "Bookmark page 41" */
        val ribbonButton: Boolean = false,
        val bookmarkLabel: String = "",
        /** The outer corner, where its ribbon hangs, is the left one. */
        val ribbonAtLeft: Boolean = false,
        val highlights: List<Highlight> = emptyList(),
        /** Where the words are that were searched. Somebody has stepped to those that are [chosen][findsChosen]. */
        val finds: List<Find> = emptyList(),
        val findsChosen: Boolean = false,
        val selected: List<Box> = emptyList(),
        val cursor: Box? = null,
    ) : Place

    /** A place on a page, in shares of its width and its height. */
    @Serializable
    data class Box(val left: Float, val top: Float, val width: Float, val height: Float)

    /** A highlight of the member, with a box for each line. It is [chosen] while the bar over it is open. */
    @Serializable
    data class Highlight(val key: String, val color: String, val boxes: List<Box>, val chosen: Boolean = false, val label: String = "")

    @Serializable
    data class Find(val key: String, val boxes: List<Box>)

    /** The words that somebody has selected on a [page], or a highlight whose bar is open, which the [kind] tells. */
    @Serializable
    data class Selection(
        val kind: String,
        val page: Int,
        override val moving: Boolean = false,
        val box: Box,
        /** Fingers have made it, and move its ends by handles. */
        override val handles: Boolean = false,
        val start: End? = null,
        val end: End? = null,
        /** Those of a highlight. */
        val markId: String = "",
        val issueId: String = "",
        override val color: String = "",
        val note: String = "",
        override val noteLabel: String = "",
        override val removable: Boolean = false,
        override val problemText: String = "",
    ) : Marked {
        override val isHighlight get() = kind == "highlight"
    }

    /** An end of the selected words: the edge of a word, as a [Box] without a width. */
    @Serializable
    data class End(val x: Float, val top: Float, val height: Float)

    @Serializable
    data class Told(val count: Int = 0, val text: String = "")

    /** Whether the [page] whose number stands in the page field has a bookmark. "Remove the bookmark of page 40" */
    @Serializable
    data class Bookmark(val page: Int, val set: Boolean = false, val note: String = "", val label: String = "")

    /** "Next issue: 24 December 2026" */
    @Serializable
    data class Neighbor(val issueId: String, val label: String)

    /** "This is the newest issue." and "All issues", which leads to the title. */
    @Serializable
    data class TitleEnd(val text: String, val label: String, val publicationId: String)

    /** Leads through what a search has found: "3 of 12 pages". */
    @Serializable
    data class FindStrip(val text: String, val hasPrevious: Boolean = false, val hasNext: Boolean = false)

    /** "Add a note" beside the bookmark that was just set on a [page], for so many milliseconds of [rest]. */
    @Serializable
    data class NoteOffer(val page: Int, val label: String, val rest: Long)

    /** The words of the shown pages in paragraphs, whose type is [size] dp high. Another size counts for books too. */
    @Serializable
    data class PagesText(
        val size: Float, val pages: List<PageText> = emptyList(), val message: String = "", val sizeHeading: String = "", val sizeSteps: List<SizeStep> = emptyList(),
    )

    /** "Larger" */
    @Serializable
    data class SizeStep(val size: Int, val label: String, val possible: Boolean = false)

    /** Those of "Page 12", or a [message] while there are none. Somebody has stepped to its finds when they are [chosen][findsChosen]. */
    @Serializable
    data class PageText(val page: Int, val title: String, val paragraphs: List<Paragraph> = emptyList(), val message: String = "", val findsChosen: Boolean = false)

    @Serializable
    data class Paragraph(val headline: Boolean = false, val pieces: List<Piece> = emptyList())

    /** One that is a [match] is what somebody has searched for. */
    @Serializable
    data class Piece(val text: String, val match: Boolean = false)

    /** There is no [direction] to choose for most magazines. */
    @Serializable
    data class ViewChoices(
        val layout: List<ViewChoice> = emptyList(),
        val direction: List<ViewChoice> = emptyList(),
        val fit: List<ViewChoice> = emptyList(),
        val paper: List<ViewChoice> = emptyList(),
    )

    @Serializable
    data class ViewHeadings(val layout: String = "", val direction: String = "", val fit: String = "", val paper: String = "")

    @Serializable
    data class ViewChoice(val value: String, val label: String)
}

/** What the step of the slider under a finger leads to: "20–21" for the page field, and "Pages 20 and 21 of 64". */
@Serializable
data class NamedStep(val page: Int, val pageText: String, val shownText: String)

/**
 * The state `reading.overview`: every page of the issue, also before its small picture is there. While the reader shows two pages,
 * they are [paired]: the two of a pair stand beside each other, and a row with the page 0 is a place beside one that stands alone.
 */
@Serializable
data class Overview(val pages: List<Page> = emptyList(), val current: Int = 0, val rightToLeft: Boolean = false, val paired: Boolean = false) {
    /** The server has drawn the [picture] that wide. It is 0 for one that is not there. */
    @Serializable
    data class Page(
        val page: Int,
        val key: String = "$page",
        val number: String = "$page",
        val aspect: Float = 1f,
        val shown: Boolean = false,
        val bookmarked: Boolean = false,
        val hasNote: Boolean = false,
        val label: String = "",
        val picture: Int = 0,
    )
}

/** The state `reading.readerSearch`: the words that were looked for in the open issue, and the pages that have them. */
@Serializable
data class ReaderSearch(
    /** The issue has text. Without it the [message] says so. */
    val searchable: Boolean = false,
    val words: String = "",
    val loading: Boolean = false,
    val failed: Boolean = false,
    val message: String = "",
    val pages: List<Item> = emptyList(),
)

/** The page that somebody has turned to before they left the app, or has only [looked at][isLook], and when. Android keeps it. */
data class LeftPage(val page: Int, val at: Long, val isLook: Boolean = false) : java.io.Serializable

/**
 * An issue that is open until [close]. The client core turns, zooms and moves its pages, holds their pictures and reports
 * where the member stands. The issue opens where the [asked] page says. After Android has ended the app it opens at the page that
 * was [left].
 */
@Stable
class ReaderModel(
    private val core: ClientCore,
    private val scope: CoroutineScope,
    asked: Page.Reader,
    dates: JsonObject,
    private var left: LeftPage?,
    private val marks: Marks,
) : PagesModel, AutoCloseable {
    private val id = asked.id

    // Whoever has read on from the named page does not come back to it.
    private val named = asked.takeIf { it.page > 0 && left?.isLook != false }
    private val watched = core.watch<Reader>(
        "reading.reader",
        "issueId" to id,
        "page" to named?.page,
        "markId" to named?.mark?.ifEmpty { null },
        "q" to asked.words.ifEmpty { null },
        "dates" to dates,
        "scrolls" to true,
    )
    private var window: JsonObject? = null

    var reader by mutableStateOf(Reader())
        private set
    override val pages get() = reader
    override val mouse = MouseOverPages(core, scope)

    override val searches = LastSearches(core, scope)

    /** The search in this issue, which the core keeps until the issue is closed. */
    var search by mutableStateOf(ReaderSearch())
        private set

    /** The small pictures of all pages, while they are [followed][followOverview]. */
    var overview by mutableStateOf(Overview())
        private set

    /** The bookmarks in this issue. */
    val bookmarks = core.shown("reading.marks", "issueId" to id)

    private val watching = scope.launch {
        var isNew = true
        watched.failing { Reader("failed", message = it.message) }.collect {
            // Whatever was asked before the core had begun has found no reader.
            if (isNew) window?.let { window -> act("resize", window) }
            isNew = false
            val left = if (it.isReading) pageToGoBackTo(it) else null
            // A turn, unlike a jump, makes the page the place where the member stands.
            if (left == null) reader = it else act("goTo", "page" to left.page, "jump" to left.isLook)
        }
    }

    private val searching = scope.launch {
        core.watch<ReaderSearch>("reading.readerSearch").failing { ReaderSearch() }.collect { search = it }
    }

    /** Asked once the issue is open. Somebody who has read on elsewhere since they left goes on from there. */
    private fun pageToGoBackTo(opened: Reader): LeftPage? {
        val left = left ?: return null
        this.left = null
        val saved = opened.issue?.item("reading")?.text("updatedAt").orEmpty()
        return left.takeIf { it.page != opened.page && (instantOf(saved)?.toEpochMilli() ?: 0) <= left.at }
    }

    /** Runs while the page can be seen. The core reports where the member stands as soon as it cannot. */
    suspend fun beSeen() {
        watched.show()
        try {
            awaitCancellation()
        } finally {
            watched.hide()
        }
    }

    /** The room for the pages in dp, and how many pixels one of those has. */
    fun resize(width: Float, height: Float, pixels: Float) {
        window = parametersOf("width" to width, "height" to height, "pixelRatio" to pixels).also { act("resize", it) }
    }

    override fun cover(isCovered: Boolean) = act("cover", "covered" to isCovered)
    override fun turn(step: Int) = act("turn", "step" to step)

    /** To a page, where the highlight with the id of a [mark] comes into sight. */
    fun goTo(page: Int, mark: String? = null) = act("goTo", "page" to page, "markId" to mark)
    fun goToStep(step: Int) = act("goTo", "step" to step)

    suspend fun nameStep(step: Int): NamedStep? = try {
        core.call<NamedStep>("reading.nameStep", "step" to step)
    } catch (_: ClientFailure) {
        null
    }

    /** The keys that are pressed while the [text][Reader.text] is there. Only who shows it knows what of it is in sight. */
    val textKeys = MutableSharedFlow<String>(extraBufferCapacity = 8)

    override fun press(key: String, extends: Boolean) = if (reader.text == null) pressPages(key, extends) else Unit.also { textKeys.tryEmit(key) }

    /** Back to the page, from its text or from a part of it that is enlarged. */
    fun goToWholePage() = pressPages("escape", extends = false)

    private fun pressPages(key: String, extends: Boolean) = act("press", "key" to key, "extends" to true.takeIf { extends })
    fun shiftPairs() = act("shiftPairs")

    override fun goBack() = act("goBack")

    /** Chooses how the pages look. The core keeps it for this device. */
    fun setView(name: String, value: String) = act("setView", name to value)
    override fun keepTab(key: String) = setView("panel", key)

    /** Chooses how the title of this issue is read. */
    fun setDirection(direction: String) = act("setDirection", "direction" to direction)

    /** Sets the bookmark of the page in the page field, or removes it. */
    override fun toggleBookmark() {
        val bookmark = reader.bookmark ?: return
        if (bookmark.set) marks.remove(id, bookmark.page, bookmark.note) else marks.set(id, bookmark.page)
    }

    override fun pressRibbon(page: Int) {
        val shown = reader.sheets.firstNotNullOfOrNull { sheet -> sheet.pages.firstOrNull { it.page == page } } ?: return
        val noted = shown.noted
        if (noted != null) marks.write(id, page, noted.text("note")) else if (shown.bookmarked) marks.remove(id, page, "") else marks.set(id, page)
    }

    override fun writeOfferedNote() {
        val offer = reader.noteOffer ?: return
        endNoteOffer()
        marks.write(id, offer.page, "")
    }

    override fun endNoteOffer() = act("endNoteOffer")

    /** Keeps the [overview] current for as long as the caller runs. The core loads its pictures only meanwhile. */
    suspend fun followOverview() = core.watch<Overview>("reading.overview", "issueId" to id).failing { Overview() }.collect { overview = it }

    /** The pages from [first] to [last] are in sight. */
    fun seeOverview(first: Int, last: Int) = act("overviewSight", "first" to first, "last" to last)

    /** The rows of the bookmarks that are in [sight], for their small pictures, or none of them. */
    fun seeMarks(sight: IntRange?) = act("marksSight", "first" to sight?.first, "last" to sight?.last)
    fun touch(phase: String, finger: Long, x: Float, y: Float, time: Long, isMouse: Boolean) =
        act("touch", "phase" to phase, "id" to finger, "x" to x, "y" to y, "time" to time, "mouse" to isMouse)

    /** A wheel, or two fingers on a touchpad, went [by] so many points to the right and down at this place. With Ctrl it [zooms]. */
    fun wheel(x: Float, y: Float, by: Offset, zooms: Boolean, time: Long) =
        act("wheel", "x" to x, "y" to y, "right" to by.x, "down" to by.y, "zooms" to zooms, "time" to time)

    /** Of pages that scroll this place, in dp, is at the upper left corner of the window. */
    fun scrolled(left: Float, top: Float) = act("scrolled", "left" to left, "top" to top)

    /** A finger on the [handle] at the start or the end of the selected words. */
    fun select(handle: String, phase: String, x: Float, y: Float) = act("select", "handle" to handle, "phase" to phase, "x" to x, "y" to y)

    /** Opens the bar over a highlight that is in sight. */
    fun openHighlight(key: String) = act("openHighlight", "key" to key)

    override suspend fun selectedText() = core.textOrNull("reading.selectedText")

    override fun highlight(color: String) {
        val selection = reader.selection ?: return
        if (selection.isHighlight) marks.recolor(selection.issueId, selection.markId, color) else marks.highlight(color)
    }

    override fun writeNote() {
        val selection = reader.selection ?: return
        scope.launch {
            val passage = selectedText()?.text("text").orEmpty()
            if (selection.isHighlight) marks.write(selection.issueId, selection.page, selection.markId, selection.note, passage) else marks.writeForSelected(id, selection.page, passage)
        }
    }

    override fun removeHighlight() {
        val selection = reader.selection ?: return
        marks.removeHighlight(selection.issueId, selection.markId)
    }

    fun retryPage(page: Int) = act("retryPage", "page" to page)
    fun retryShown() = act("retryShown")

    /** Looks for the [words] in this issue, also again after a failure. Without words the search ends. */
    override fun find(words: String) = act("find", "q" to words)
    override suspend fun enterSearch(words: String) = core.stepped("reading.enterSearch", "q" to words)
    override fun findSelected() = act("findSelected")
    override fun stepFind(step: Int) = act("stepFind", "step" to step)
    fun goToFind(page: Int) = act("goToFind", "page" to page)
    override suspend fun marksText() = core.textOrNull("reading.marksText")
    override suspend fun gestures(): Gestures? {
        val isPair = reader.text == null && reader.sheets.any { it.side == 0 && it.pages.size == 2 }
        return core.gesturesOn(reader.issue?.text("kind").orEmpty(), twoPages = isPair)
    }

    /** Chooses how large the type of the words is, which books have as well. */
    fun setTextSize(size: Int) {
        scope.launch {
            try {
                core.perform("books.setView", "size" to size)
            } catch (_: ClientFailure) {
                // The steps come from the core, which knows them.
            }
        }
    }

    /** Puts the words in the place of the pages, or the pages back. */
    fun readAsText(on: Boolean) = act("readAsText", "on" to on)

    /** By which share of its window the text moves for this [key], unless the key has turned the page. */
    suspend fun pressInText(key: String, atStart: Boolean, atEnd: Boolean): Float = try {
        core.call<Item>("reading.press", "key" to key, "atStart" to atStart, "atEnd" to atEnd).number("textBy").toFloat()
    } catch (_: ClientFailure) {
        0f
    }

    /** Reads an issue again that could not be opened. */
    fun retry() = watched.retry()

    private fun act(name: String, vararg parameters: Pair<String, Any?>) = act(name, parametersOf(*parameters))

    private fun act(name: String, parameters: JsonObject) {
        scope.launch {
            try {
                core.perform("reading.$name", parameters)
            } catch (_: ClientFailure) {
                // The issue is not open yet, or not any more.
            }
        }
    }

    /** How many pictures somebody waits for, those among them that are asked for after a rest. */
    var awaited = 0
        private set

    /**
     * The picture of a page in one of the widths that the server draws, made for a place of this [size] after a [rest] in
     * milliseconds. Null when it is gone. It answers on the main thread, whatever dispatcher asks.
     */
    internal suspend fun picture(page: Int, drawn: Int, size: IntSize, rest: Long): PagePicture? {
        awaited++
        try {
            delay(rest)
            val bytes = core.take("reading.picture", parametersOf("issueId" to id, "page" to page, "width" to drawn))
            return withContext(Dispatchers.Main.immediate) { withContext(Dispatchers.Default) { PagePicture.of(bytes, size) } }
        } catch (_: ClientFailure) {
            return null
        } catch (_: IOException) {
            return null
        } finally {
            awaited--
        }
    }

    override fun close() {
        watching.cancel()
        searching.cancel()
    }
}
