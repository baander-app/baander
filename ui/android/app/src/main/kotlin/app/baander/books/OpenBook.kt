package app.baander.books

import app.baander.core.Item
import app.baander.reading.Marked
import app.baander.reading.OpenPages
import app.baander.reading.Reader
import kotlinx.serialization.Serializable

/** The state `books.reader`: an open book. Boxes are in dp from the upper left corner of the browser view. */
@Serializable
data class OpenBook(
    val status: String = "opening",
    val book: Item? = null,
    val busy: Boolean = false,
    val message: String = "",
    val mayRetry: Boolean = false,
    /** Stands below the cover until the pages are there. */
    val openingText: String = "",
    /** How many commands there have been for the engine. */
    val commands: Int = 0,
    /** "The Road North", "38 %" and "12 minutes left in this chapter". The first and the last can be empty. */
    val chapterText: String = "",
    val shareText: String = "",
    val timeLeftText: String = "",
    /** The value of the slider, and "The Road North, 38 %". */
    val share: Float = 0f,
    val placeText: String = "",
    /** What a screen reader hears at a turn. */
    val shownText: String = "",
    /** Grows with each turn. */
    val shownCount: Int = 0,
    val pages: List<Page> = emptyList(),
    val rightToLeft: Boolean = false,
    override val leftTurn: Reader.Turn = Reader.Turn(),
    override val rightTurn: Reader.Turn = Reader.Turn(),
    val bookmark: Bookmark = Bookmark(),
    /** "Back to The Road North" and ", 38 %", or nothing without a jump. */
    val returnStart: String = "",
    val returnEnd: String = "",
    /** The member has read on from where the book opened. */
    val turned: Boolean = false,
    val view: View = View(),
    val viewChoices: ViewChoices = ViewChoices(),
    val viewHeadings: ViewHeadings = ViewHeadings(),
    val sizeSteps: List<SizeStep> = emptyList(),
    /** The publisher laid out every page, so nothing about its text can be chosen. */
    val fixed: Boolean = false,
    override val selection: Selection? = null,
    val note: Note? = null,
    val link: Link? = null,
    /** Why a part in sight is missing. */
    val failedText: String = "",
    override val wordCursor: Boolean = false,
    override val barAsked: Int = 0,
    override val spoken: Reader.Told = Reader.Told(),
    override val notice: Reader.Told = Reader.Told(),
    override val highlightColors: List<Reader.ViewChoice> = emptyList(),
    override val taps: Int = 0,
    /** Counts the reasons for the controls to come back by themselves, such as the end of the book. */
    val wakes: Int = 0,
    override val controlsRest: Long = 3_000,
) : OpenPages {
    /** The engine has something to show, or soon will. */
    val isOpening get() = status == "opening" || status == "preparing"
    val isReading get() = status == "reading"

    /** A page in sight, with its [text] for a screen reader. */
    @Serializable
    data class Page(
        val left: Float,
        val top: Float,
        val width: Float,
        val height: Float,
        val text: String = "",
        val bookmarked: Boolean = false,
        /** The outer corner, where its ribbon hangs, is the left one. */
        val ribbonAtLeft: Boolean = false,
    )

    @Serializable
    data class Box(val left: Float, val top: Float, val width: Float, val height: Float)

    @Serializable
    data class Bookmark(val set: Boolean = false, val label: String = "")

    /** How every book looks on this device, and the part of the [panel] that was open last. */
    @Serializable
    data class View(
        val pages: String = "",
        val size: Int = 100,
        val margins: String = "",
        val lines: String = "",
        val simple: Boolean = false,
        val paper: String = "",
        val panel: String = "",
    )

    @Serializable
    data class ViewChoices(
        val pages: List<Reader.ViewChoice> = emptyList(),
        val margins: List<Reader.ViewChoice> = emptyList(),
        val lines: List<Reader.ViewChoice> = emptyList(),
        val paper: List<Reader.ViewChoice> = emptyList(),
    )

    @Serializable
    data class ViewHeadings(
        val pages: String = "", val size: String = "", val margins: String = "", val lines: String = "", val simple: String = "", val paper: String = "",
    )

    @Serializable
    data class SizeStep(val size: Int, val label: String, val possible: Boolean = false)

    @Serializable
    data class Selection(
        val kind: String,
        val bookId: String = "",
        val key: String = "",
        val markId: String = "",
        /** "The Road North, 38 %" */
        val title: String = "",
        override val color: String = "",
        val note: String = "",
        val box: Box,
        override val moving: Boolean = false,
        override val noteLabel: String = "",
        override val removable: Boolean = false,
        override val problemText: String = "",
    ) : Marked {
        override val isHighlight get() = kind == "highlight"
        val which get() = WhichMark(bookId, key, markId)

        // The engine draws them, and does not say whose hand it was.
        override val handles get() = !isHighlight
    }

    /** What stands behind the number of a note that was pressed, whose place is the [box]. */
    @Serializable
    data class Note(val title: String = "", val paragraphs: List<List<Run>> = emptyList(), val box: Box, val goText: String = "")

    @Serializable
    data class Run(val text: String, val bold: Boolean = false, val italic: Boolean = false, val raised: Boolean = false)

    /** The question about a link that leads out of the book. */
    @Serializable
    data class Link(val title: String = "", val address: String = "", val confirm: String = "")
}

/** The state `books.contents`: the chapters of the open book, of which the one at [current] is in sight. */
@Serializable
data class Contents(val loading: Boolean = true, val message: String = "", val current: Int? = null, val rows: List<Item> = emptyList())

/** The state `books.readerSearch`: what the open book has of the [words] that were looked for. */
@Serializable
data class BookSearch(
    val words: String = "", val loading: Boolean = false, val failed: Boolean = false, val message: String = "", val finds: List<Item> = emptyList(),
)
