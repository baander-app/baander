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
    /** "Back to The Road North," and " 38 %", or nothing without a jump. */
    val returnStart: String = "",
    val returnEnd: String = "",
    /** The member has read on from where the book opened. */
    val turned: Boolean = false,
    val view: View = View(),
    val viewChoices: ViewChoices = ViewChoices(),
    val viewHeadings: ViewHeadings = ViewHeadings(),
    /** The book has words, as far as anybody knows yet. */
    val offersSearch: Boolean = true,
    val sizeSteps: List<Reader.SizeStep> = emptyList(),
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
    override val wakes: Int = 0,
    override val findStrip: Reader.FindStrip? = null,
    override val placeProblem: String = "",
    /** What the end of the book leads to. */
    val wayOn: WayOn? = null,
    val noteOffer: NoteOffer? = null,
    /** A part of a page is enlarged, and nothing else is there meanwhile. */
    val enlarged: Enlarged? = null,
    override val controlsRest: Long = 3_000,
) : OpenPages {
    /** The engine has something to show, or soon will. */
    val isOpening get() = status == "opening" || status == "preparing"
    val isReading get() = status == "reading"

    /** In which the book is written, or nothing where its file does not tell. */
    val language get() = book?.text("language").orEmpty()

    /** A page in sight, with its [text] for a screen reader. */
    @Serializable
    data class Page(
        val left: Float,
        val top: Float,
        val width: Float,
        val height: Float,
        val text: String = "",
        val bookmarked: Boolean = false,
        /** Its bookmark when that has a note, as a row of the list of marks. */
        val noted: Item? = null,
        /** Whether its corner is a button, and what that does: "Bookmark the right page" */
        val ribbonButton: Boolean = false,
        val bookmarkLabel: String = "",
        /** The outer corner, where its ribbon hangs, is the left one. */
        val ribbonAtLeft: Boolean = false,
    )

    /** "Next book" with its [name] and [bookId], or "All books" without them. */
    @Serializable
    data class WayOn(val label: String, val bookId: String = "", val name: String = "", val language: String = "")

    /** "Add a note" for the [mark] that was just set on the page with this number, for so many milliseconds of [rest]. */
    @Serializable
    data class NoteOffer(val page: Int, val label: String, val rest: Long, val mark: Item)

    /** "Whole page" */
    @Serializable
    data class Enlarged(val part: String, val label: String)

    @Serializable
    data class Box(val left: Float, val top: Float, val width: Float, val height: Float)

    @Serializable
    data class Bookmark(val set: Boolean = false, val label: String = "", val page: Int = 0)

    /** How every book looks on this device, and the part of the [panel] that was open last. */
    @Serializable
    data class View(
        val pages: String = "",
        val size: Int = 100,
        val margins: String = "",
        val lines: String = "",
        val typeface: String = "",
        val paper: String = "",
        val panel: String = "",
    )

    @Serializable
    data class ViewChoices(
        val pages: List<Reader.ViewChoice> = emptyList(),
        val margins: List<Reader.ViewChoice> = emptyList(),
        val lines: List<Reader.ViewChoice> = emptyList(),
        val paper: List<Reader.ViewChoice> = emptyList(),
        val typeface: List<Reader.ViewChoice> = emptyList(),
    )

    @Serializable
    data class ViewHeadings(
        val pages: String = "", val size: String = "", val margins: String = "", val lines: String = "", val paper: String = "",
        val typeface: String = "",
    )

    @Serializable
    data class Selection(
        val kind: String,
        val bookId: String = "",
        val key: String = "",
        val markId: String = "",
        /** "The Road North, 38 %" */
        val title: String = "",
        val text: String = "",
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

/** The state `books.contents`: the chapters of the open book, of which the one at [current] is in sight, and what their [shares][sharesText] mean. */
@Serializable
data class Contents(
    val loading: Boolean = true, val message: String = "", val current: Int? = null, val sharesText: String = "", val rows: List<Item> = emptyList(),
)

/** The state `books.readerSearch`: what the open book has of the [words] that were looked for. */
@Serializable
data class BookSearch(
    val words: String = "", val loading: Boolean = false, val failed: Boolean = false, val message: String = "", val finds: List<Item> = emptyList(),
)
