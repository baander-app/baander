package app.baander.books

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.Page
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.call
import app.baander.core.failing
import app.baander.core.json
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.core.shown
import app.baander.core.watch
import app.baander.reading.LastSearches
import app.baander.reading.MouseOverPages
import app.baander.reading.PagesModel
import app.baander.reading.gesturesOn
import app.baander.reading.stepped
import app.baander.reading.textOrNull
import kotlinx.coroutines.CompletableDeferred
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.launch
import kotlinx.serialization.SerializationException
import kotlinx.serialization.json.JsonObject

/** The engine that lays out the pages of a book, in whatever draws them. */
fun interface PageEngine {
    /** Gives it a command of the client core, as JSON. */
    fun send(command: String)
}

/**
 * A book that is open until [close]. The client core decides what the [PageEngine] shows, and this hands the messages on
 * between the two. The book opens at the place that the [page] names, or without one where the member stopped. Once they
 * [have read on][hasReadOn] from that place it counts no more. Until a member has chosen a size for the text it follows the
 * [textSize] of the device, in percent.
 */
@Stable
class BookReaderModel(
    private val core: ClientCore, private val scope: CoroutineScope, page: Page.BookReader, hasReadOn: Boolean, textSize: Int, private val marks: BookMarks,
) : PagesModel, AutoCloseable {
    private val id = page.id
    private val watched = core.watch<OpenBook>(
        "books.reader",
        "bookId" to id,
        "address" to BookFiles.ADDRESS,
        "place" to parametersOf("section" to page.section, "character" to page.character).takeIf { page.section > 0 && !hasReadOn },
        "q" to page.words.ifEmpty { null },
        "simpleFont" to BookFiles.SIMPLE_FONT,
        "typefaces" to BookFiles.typefaces,
        "enlarges" to true,
        "systemTextSize" to textSize,
    )

    var book by mutableStateOf(OpenBook())
        private set
    override val pages get() = book
    override val mouse = MouseOverPages(core, scope)
    override val searches = LastSearches(core, scope)
    var contents by mutableStateOf(Contents())
        private set

    /** The search in this book, which the core keeps until the book is closed. */
    var search by mutableStateOf(BookSearch())
        private set
    val bookmarks = core.shown("books.marks", "bookId" to id)

    private var engine: PageEngine? = null
    private var isClosed = false

    /** How many engines have ended by themselves. Another one goes on where the last one was. */
    var lost by mutableIntStateOf(0)
        private set
    private var lostInTurn by mutableIntStateOf(0)
    private var isSeen = false

    /** Several engines have ended one after the other without a turn between them, so the next one would too. */
    val hasGivenUp get() = lostInTurn >= PATIENCE

    /** The core knows of the book. It refuses what is asked of it before. */
    private val begun = CompletableDeferred<Unit>()

    private val watching = listOf(
        scope.launch {
            var told = 0
            watched.failing { OpenBook("failed", message = it.message) }.collect {
                begun.complete(Unit)
                book = it
                if (it.commands == told) return@collect
                told = it.commands
                handOn()
            }
        },
        scope.launch { core.watch<Contents>("books.contents").failing { Contents(loading = false, message = it.message) }.collect { contents = it } },
        scope.launch { core.watch<BookSearch>("books.readerSearch").failing { BookSearch() }.collect { search = it } },
    )

    private suspend fun handOn() {
        val commands = try {
            core.call<List<JsonObject>>("books.takeCommands")
        } catch (_: ClientFailure) {
            return
        }
        for (command in commands) engine?.send("$command")
    }

    /** An [event] of this [engine], as JSON. The first one of each says that it takes commands. */
    fun hear(event: String, engine: PageEngine) {
        // The page of a closed book is there until it has moved away. The core would take its words for those of the next one.
        if (isClosed) return
        val told = try {
            json.parseToJsonElement(event) as? JsonObject ?: return
        } catch (_: SerializationException) {
            return
        }
        when (Item(told).text("type")) {
            "ready" -> this.engine = engine
            "place" -> if (Item(told).text("by") != "open") lostInTurn = 0
        }
        // What an engine still says that another one has taken the place of is about nothing that is shown.
        if (this.engine === engine) act("hear", "event" to told)
    }

    /** Android has ended the [engine], or it has failed. */
    fun lose(engine: PageEngine) {
        if (this.engine === engine) this.engine = null
        // Android takes the memory of what nobody sees, which says nothing of the book.
        if (isSeen) lostInTurn++
        lost++
    }

    /** Runs while the pages can be seen. The core reports where the member stands as soon as they cannot. */
    suspend fun beSeen() {
        watched.show()
        isSeen = true
        try {
            awaitCancellation()
        } finally {
            isSeen = false
            watched.hide()
        }
    }

    /** The [width] of the pages in dp, and how much of their lower edge the words have to leave to the controls. */
    suspend fun resize(width: Float, roomBelow: Float) {
        begun.await()
        perform("resize", "width" to width, "roomBelow" to roomBelow)
    }

    override fun cover(isCovered: Boolean) = act("cover", "covered" to isCovered)
    override fun turn(step: Int) = act("turn", "step" to step)
    override fun press(key: String, extends: Boolean) = act("press", "key" to key, "extends" to true.takeIf { extends })
    override fun goBack() = act("goBack")

    /** To the `place` that a chapter, a bookmark or a find has. */
    fun goTo(place: Item?) {
        if (place != null) act("goTo", "place" to place.json)
    }

    fun goTo(share: Float) = act("goTo", "share" to share)

    /** Further on or back by a press of a key on the slider. */
    fun goBy(direction: Int) = act("goTo", "by" to direction * KEY_STEP)

    /** What the place is called that has this [share] of the book before it. */
    suspend fun nameOf(share: Float): String = try {
        core.call<Item>("books.nameShare", "share" to share).text("text")
    } catch (_: ClientFailure) {
        ""
    }

    /** Chooses how the pages look. The core keeps it for all books on this device. */
    fun setView(name: String, value: Any) = act("setView", name to value)

    /** The size of text on the device, in percent, once that has changed. */
    fun followTextSize(percent: Int) = act("setSystemTextSize", "size" to percent)

    /** Whether the pages turn without a movement. */
    suspend fun keepStill(still: Boolean) {
        begun.await()
        perform("setStill", "still" to still)
    }

    override fun keepTab(key: String) = setView("panel", key)

    override fun toggleBookmark() {
        marks.switchBookmark()
    }

    override fun pressRibbon(page: Int) {
        val noted = book.pages.getOrNull(page)?.noted
        if (noted != null) marks.write(noted) else marks.switchBookmark(page)
    }

    override fun writeOfferedNote() {
        val offer = book.noteOffer ?: return
        endNoteOffer()
        marks.write(offer.mark)
    }

    override fun endNoteOffer() = act("endNoteOffer")
    override suspend fun selectedText() = core.textOrNull("books.selectedText")
    override suspend fun marksText() = core.textOrNull("books.marksText")
    override suspend fun gestures() = core.gesturesOn(if (book.offersSearch) "book" else "pictureBook", twoPages = book.pages.size == 2)

    /** Back from an enlarged picture or table to its page. */
    fun shrink() = act("shrink")

    override fun highlight(color: String) {
        val selection = book.selection ?: return
        if (selection.isHighlight) marks.recolor(selection.which, color) else marks.highlight(color)
    }

    override fun writeNote() {
        val selection = book.selection ?: return
        if (selection.isHighlight) marks.write(selection.which, selection.title, selection.note, selection.text) else marks.writeForSelected(id, selection.title, selection.text)
    }

    override fun removeHighlight() {
        val selection = book.selection ?: return
        marks.remove(selection.which)
    }

    fun closeNote() = act("closeNote")
    fun goToNote() = act("goToNote")
    fun closeLink() = act("closeLink")
    fun retrySections() = act("retrySections")

    /** Looks for the [words] in this book, also again after a failure. Without words the search ends. */
    override fun find(words: String) = act("find", "q" to words)
    override suspend fun enterSearch(words: String) = core.stepped("books.enterSearch", "q" to words)
    override fun findSelected() = act("findSelected")
    override fun stepFind(step: Int) = act("stepFind", "step" to step)
    fun goToFind(index: Int) = act("goToFind", "index" to index)

    /** Opens a book again that has failed. */
    fun retry() {
        lostInTurn = 0
        if (!book.isReading) watched.retry()
    }

    private fun act(name: String, vararg parameters: Pair<String, Any?>) {
        scope.launch { perform(name, *parameters) }
    }

    private suspend fun perform(name: String, vararg parameters: Pair<String, Any?>) = try {
        core.perform("books.$name", *parameters)
    } catch (_: ClientFailure) {
        // The book is not open yet, or not any more.
    }

    override fun close() {
        isClosed = true
        for (job in watching) job.cancel()
    }

    private companion object {
        /** So many engines may end one after the other. */
        const val PATIENCE = 3

        /** The share of the book that an arrow key on the slider passes. */
        const val KEY_STEP = 0.01
    }
}
