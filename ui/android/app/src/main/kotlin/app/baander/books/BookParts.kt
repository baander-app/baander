package app.baander.books

import androidx.compose.foundation.focusGroup
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.text
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import app.baander.R
import app.baander.core.Item
import app.baander.design.BaanderTheme
import app.baander.design.BarButton
import app.baander.design.Button
import app.baander.design.FloatingCard
import app.baander.design.LowBarHeight
import app.baander.design.SetPiece
import app.baander.design.SetText
import app.baander.design.ShareSlider
import app.baander.design.Sheet
import app.baander.design.Skeleton
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.inLanguage
import app.baander.design.over
import app.baander.design.rememberShareChoice
import app.baander.library.Nothing
import app.baander.reading.BarPlace
import app.baander.reading.FindStrip
import app.baander.reading.FoundMessage
import app.baander.reading.LowerBar
import app.baander.reading.Options
import app.baander.reading.Paper
import app.baander.reading.Part
import app.baander.reading.ReaderRoom
import app.baander.reading.SearchField
import app.baander.reading.TextSizes
import app.baander.reading.ViewOrHelp
import app.baander.reading.WayBack
import app.baander.reading.lastSearches
import app.baander.reading.placeBar
import app.baander.reading.readAsPart
import app.baander.viewing.heightOf
import kotlin.time.Duration.Companion.milliseconds
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first

/**
 * The lower bar: the chapter, the share of the book that is read, and what is left of the chapter, with the slider over the
 * whole book. In [hasTwoRows] the slider stands above the words. It tells its [height][onHeight] above the edge of the screen.
 * The end of the book leads to another one, whose id is for [onBook], or with an empty one to all books.
 */
@Composable
internal fun PlaceBar(model: BookReaderModel, room: ReaderRoom, onBook: (String) -> Unit, modifier: Modifier, onHeight: (Dp) -> Unit) = LowerBar(room, modifier) {
    Box(Modifier.heightOf { onHeight(it + LineAbove) }) { if (hasTwoRows(room)) PlaceInTwoRows(model, onBook) else PlaceInOneRow(model, room, onBook) }
}

/** One row has no room for everything in narrow pages or with a large text. A low window has none for a second one. */
@Composable
private fun hasTwoRows(room: ReaderRoom) = !room.isLow && (room.isNarrow || BaanderTheme.hasLargeText)

/** How high the lower bar is above the edge of the screen, before it was there to be measured. */
@Composable
internal fun expectedBarHeight(room: ReaderRoom): Dp = if (room.isLow) LowBarHeight else if (hasTwoRows(room)) BarRow * 2 + LineAbove else BarRow + 12.dp + LineAbove

private val BarRow = 48.dp
private val LineAbove = 1.dp

@Composable
private fun PlaceInOneRow(model: BookReaderModel, room: ReaderRoom, onBook: (String) -> Unit) = BoxWithConstraints(Modifier.padding(vertical = if (room.isLow) 0.dp else 6.dp)) {
    val book = model.book
    // Each part has its place whatever it says, so that the slider keeps its length below a finger. Narrow pages have no time there.
    val words = minOf(448.dp, maxWidth * if (room.isNarrow) 0.4f else 0.3f)
    Row(horizontalArrangement = Arrangement.spacedBy(16.dp), verticalAlignment = Alignment.CenterVertically) {
        Row(Modifier.width(words), verticalAlignment = Alignment.CenterVertically) {
            val hasBack = book.returnStart.isNotEmpty()
            val hasBoth = words >= BothFrom && book.chapterText.isNotEmpty()
            if (hasBack) WayBack(book.returnStart, model::goBack, Modifier.widthIn(max = if (hasBoth) words * 0.6f else words), book.returnEnd)
            if (!hasBack || hasBoth) Chapter(book, Modifier.weight(1f))
        }
        PlaceSlider(model, Modifier.weight(1f))
        Share(book)
        if (!room.isNarrow && !BaanderTheme.hasLargeText) {
            Box(Modifier.width(with(LocalDensity.current) { maxOf(TimeLeftPlace.toDp(), StripPlace) }), Alignment.CenterEnd) {
                if (book.hasMoreAtEnd) AtEnd(model, onBook) else TimeLeft(book)
            }
        } else if (book.hasMoreAtEnd) {
            Box(Modifier.widthIn(max = StripPlace)) { AtEnd(model, onBook) }
        }
    }
}

/** Something takes the place of the time that is left: the finds of a search, or what follows the book. */
private val OpenBook.hasMoreAtEnd get() = findStrip != null || wayOn != null

@Composable
private fun AtEnd(model: BookReaderModel, onBook: (String) -> Unit, modifier: Modifier = Modifier) {
    val (strip, wayOn) = model.book.run { findStrip to wayOn }
    if (strip != null) FindStrip(strip, model, modifier) else if (wayOn != null) BarButton(wayOn.label, { onBook(wayOn.bookId) }, modifier, name = wayOn.name)
}

/** Three buttons with "300 of 500" between them. */
private val StripPlace = 224.dp

/** The words of the lower bar have so much room for the way back and the chapter beside each other. */
private val BothFrom = 280.dp

/** "59 minutes left in this chapter" fits in. */
private val TimeLeftPlace = 200.sp

/**
 * Everything keeps its height, because the pages end above this bar and would be laid out anew. The second row has room for one
 * thing beside the share: the finds, the way back, what follows the book, or the chapter.
 */
@Composable
private fun PlaceInTwoRows(model: BookReaderModel, onBook: (String) -> Unit) = Column {
    val book = model.book
    PlaceSlider(model, Modifier.fillMaxWidth())
    Row(Modifier.fillMaxWidth().heightIn(min = BarRow), Arrangement.spacedBy(12.dp), Alignment.CenterVertically) {
        if (book.hasMoreAtEnd || book.returnStart.isNotEmpty()) {
            Box(Modifier.weight(1f)) {
                val isBack = book.findStrip == null && book.returnStart.isNotEmpty()
                // In line with the chapter, whose place it takes.
                if (isBack) WayBack(book.returnStart, model::goBack, end = book.returnEnd) else AtEnd(model, onBook, Modifier.offset(x = (-12).dp))
            }
            Share(book)
        } else {
            Chapter(book, Modifier.weight(1f))
            Share(book)
            if (!BaanderTheme.hasLargeText) TimeLeft(book)
        }
    }
    if (BaanderTheme.hasLargeText) Box(Modifier.padding(bottom = 6.dp)) { TimeLeft(book) }
}

@Composable
private fun PlaceSlider(model: BookReaderModel, modifier: Modifier) {
    val book = model.book
    val choice = rememberShareChoice(book.share, model::goTo, model::goBy)
    var heldName by remember { mutableStateOf("") }
    LaunchedEffect(choice.held) { heldName = choice.held?.let { model.nameOf(it) }.orEmpty() }
    ShareSlider(choice, stringResource(R.string.book_place), heldName.ifEmpty { book.placeText }, heldName, modifier, mirrored = book.rightToLeft)
}

@Composable
private fun Chapter(book: OpenBook, modifier: Modifier) = Text(book.chapterText, TextRole.BodySm, modifier, cut = true)

@Composable
private fun Share(book: OpenBook) = Text(book.shareText, TextRole.BodySm)

@Composable
private fun TimeLeft(book: OpenBook) {
    if (book.timeLeftText.isNotEmpty()) Text(book.timeLeftText, TextRole.BodySm, color = BaanderTheme.colors.mutedForeground)
}

/** The chapters of the open book. The list opens with the one in sight in the middle, which gets the [first] focus. */
@Composable
internal fun ContentsOfBook(contents: Contents, onChoose: (place: Item) -> Unit, first: FocusRequester, end: PaddingValues) {
    if (contents.loading) return
    if (contents.message.isNotEmpty()) return Nothing(contents.message)
    val state = remember { LazyListState(contents.current ?: 0) }
    LaunchedEffect(state) {
        val current = contents.current ?: return@LaunchedEffect
        snapshotFlow { state.layoutInfo.visibleItemsInfo.isNotEmpty() }.first { it }
        val row = state.layoutInfo.visibleItemsInfo.firstOrNull { it.index == current } ?: return@LaunchedEffect
        val room = state.layoutInfo.run { viewportEndOffset - viewportStartOffset }
        state.scrollToItem(current, -(room - row.size) / 2)
    }
    SharesHead(contents.sharesText, Modifier.padding(start = 8.dp, top = 8.dp, end = 8.dp))
    LazyColumn(Modifier.fillMaxSize().focusGroup(), state, end, verticalArrangement = Arrangement.spacedBy(2.dp)) {
        items(contents.rows, { it.text("key") }) { chapter ->
            val isCurrent = chapter.isTrue("current")
            ChapterRow(chapter, isCurrent, onChoose, if (isCurrent) Modifier.focusRequester(first) else Modifier)
        }
    }
}

/**
 * The search in the open book: a field, and what it has of the words, or without words what was searched before. The finds in
 * sight are marked.
 */
@Composable
internal fun FindsInBook(
    model: BookReaderModel, list: LazyListState, onFind: (String) -> Unit, onChoose: (index: Int) -> Unit, first: FocusRequester, end: PaddingValues,
) {
    val colors = BaanderTheme.colors
    val search = model.search
    SearchField(search.words, onFind, { model.find("") }, first)
    LaunchedEffect(model) { model.searches.follow() }
    LazyColumn(Modifier.fillMaxSize(), list, end, verticalArrangement = Arrangement.spacedBy(2.dp)) {
        if (search.loading) {
            item("loading") {
                val name = stringResource(R.string.book_searching)
                Skeleton(Modifier.padding(horizontal = 8.dp).semantics { contentDescription = name })
            }
        }
        if (search.message.isNotEmpty()) {
            item("message") {
                Box(Modifier.padding(8.dp, 4.dp)) { FoundMessage(search.message, if (search.failed) colors.destructive else colors.mutedForeground) }
            }
        }
        if (search.failed) {
            item("again") { Button(stringResource(R.string.try_again), { onFind(search.words) }, Modifier.padding(horizontal = 8.dp)) }
        }
        if (search.words.isEmpty()) lastSearches(model.searches, onFind)
        items(search.finds, { it.text("key") }) { find -> FindRow(find, model.book.language, { onChoose(find.number("index").toInt()) }) }
    }
}

/** How the pages of every book look on this device. */
@Composable
internal fun BookViewSheet(model: BookReaderModel, onDismiss: () -> Unit) {
    val book = model.book
    val view = book.view
    val choices = book.viewChoices
    val headings = book.viewHeadings
    ViewOrHelp(model, onDismiss) {
        Options(headings.pages, choices.pages, view.pages, { model.setView("pages", it) })
        if (!book.fixed) {
            TextSizes(headings.size, book.sizeSteps) { model.setView("size", it) }
            Options(headings.typeface, choices.typeface, view.typeface, { model.setView("typeface", it) })
            Options(headings.margins, choices.margins, view.margins, { model.setView("margins", it) })
            Options(headings.lines, choices.lines, view.lines, { model.setView("lines", it) })
        }
        Options(headings.paper, choices.paper, view.paper, { model.setView("paper", it) }) { Paper.of(it).swatch }
    }
}

/** What the [note] says, in the [language] of the book. A screen reader has it in one piece and reads it by itself. */
@Composable
private fun NoteText(note: OpenBook.Note, language: String) {
    val words = note.paragraphs.joinToString("\n") { runs -> runs.joinToString("") { it.text } }
    // Android tells of what is new in a window before it tells of the window. What changes later comes after the title.
    var isRead by remember(words) { mutableStateOf(false) }
    LaunchedEffect(words) {
        delay(NoteReadAfter)
        isRead = true
    }
    Column(
        Modifier.clearAndSetSemantics {
            liveRegion = LiveRegionMode.Polite
            text = if (isRead) inLanguage(words, language) else AnnotatedString("")
        },
        Arrangement.spacedBy(8.dp),
    ) {
        for (paragraph in note.paragraphs) SetText(paragraph.map { SetPiece(it.text, it.bold, it.italic, it.raised) }, TextRole.Body)
    }
}

/** The window or the card of the note is there by then. */
private val NoteReadAfter = 500.milliseconds

/** What the pressed note says: in a sheet where the window is [narrow][isNarrow], and otherwise beside its number, in what is [free] of the window. */
@Composable
internal fun NoteOver(
    note: OpenBook.Note, language: String, isNarrow: Boolean, inset: StageInset, free: Density.(IntSize) -> Rect, model: BookReaderModel, onDone: () -> Unit,
) {
    if (isNarrow) {
        return Sheet(note.title, model::closeNote, showsPage = true) {
            Column(Modifier.padding(horizontal = 12.dp), Arrangement.spacedBy(8.dp)) {
                NoteText(note, language)
                Button(note.goText, model::goToNote, Modifier.fillMaxWidth().padding(top = 8.dp))
            }
        }
    }
    var hasFocus by remember { mutableStateOf(false) }
    // It loses the focus before it goes.
    DisposableEffect(Unit) { onDispose { if (hasFocus) onDone() } }
    val using = Modifier.onFocusChanged { if (it.hasFocus || model.book.note != null) hasFocus = it.hasFocus }
    Layout(
        { FloatingCard(note.title, { Button(note.goText, model::goToNote) }, using.over().readAsPart(Part.OverPages)) { NoteText(note, language) } },
        Modifier.fillMaxSize(),
    ) { cards, window ->
        val whole = IntSize(window.maxWidth, window.maxHeight)
        val card = cards.single().measure(Constraints(maxWidth = minOf(360.dp.roundToPx(), whole.width), maxHeight = whole.height / 2))
        layout(whole.width, whole.height) {
            val place = BarPlace(note.box.inStage(this@Layout, inset), emptyList(), free(whole))
            placeBar(IntSize(card.width, card.height), place, NoteGap)?.let { card.place(it) }
        }
    }
}

/** In a narrower window a note comes in a sheet from below. */
internal val NoteBesideFrom = 768.dp

/** How far a note is from its number. */
private val NoteGap = 12.dp
