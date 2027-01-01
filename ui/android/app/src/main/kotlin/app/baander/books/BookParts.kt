package app.baander.books

import androidx.compose.foundation.focusGroup
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.input.rememberTextFieldState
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
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.layout.Layout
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
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Item
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.FloatingCard
import app.baander.design.OptionButton
import app.baander.design.SetPiece
import app.baander.design.SetText
import app.baander.design.ShareSlider
import app.baander.design.Sheet
import app.baander.design.Skeleton
import app.baander.design.SwitchRow
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.over
import app.baander.design.rememberShareChoice
import app.baander.library.Nothing
import app.baander.reading.BarPlace
import app.baander.reading.FoundMessage
import app.baander.reading.LowerBar
import app.baander.reading.Paper
import app.baander.reading.Reader
import app.baander.reading.WordsField
import app.baander.reading.placeBar
import app.baander.reading.readAsPart
import kotlin.time.Duration.Companion.milliseconds
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.first

/** The lower bar: the chapter, the share of the book that is read, and what is left of the chapter, with the slider over the whole book. */
@Composable
internal fun PlaceBar(model: BookReaderModel, modifier: Modifier) = LowerBar(modifier) {
    val book = model.book
    val choice = rememberShareChoice(book.share, model::goTo, model::goBy)
    var heldName by remember { mutableStateOf("") }
    LaunchedEffect(choice.held) { heldName = choice.held?.let { model.nameOf(it) }.orEmpty() }
    val slider = @Composable { place: Modifier ->
        ShareSlider(choice, stringResource(R.string.book_place), heldName.ifEmpty { book.placeText }, heldName, place, mirrored = book.rightToLeft)
    }
    val chapter = @Composable { place: Modifier -> Text(book.chapterText, TextRole.BodySm, place, cut = true) }
    val share = @Composable { Text(book.shareText, TextRole.BodySm) }
    val timeLeft = @Composable {
        if (book.timeLeftText.isNotEmpty()) Text(book.timeLeftText, TextRole.BodySm, color = BaanderTheme.colors.mutedForeground)
    }
    val hasLargeText = BaanderTheme.hasLargeText
    BoxWithConstraints(Modifier.weight(1f)) {
        if (maxWidth >= OneRowFrom && !hasLargeText) {
            Row(horizontalArrangement = Arrangement.spacedBy(16.dp), verticalAlignment = Alignment.CenterVertically) {
                if (book.chapterText.isNotEmpty()) chapter(Modifier.widthIn(max = 240.dp))
                slider(Modifier.weight(1f))
                share()
                timeLeft()
            }
        } else {
            Column {
                slider(Modifier.fillMaxWidth())
                Row(Modifier.fillMaxWidth(), Arrangement.spacedBy(12.dp), Alignment.CenterVertically) {
                    chapter(Modifier.weight(1f))
                    share()
                    if (!hasLargeText) timeLeft()
                }
                if (hasLargeText) timeLeft()
                Spacer(Modifier.height(6.dp))
            }
        }
    }
}

/** A lower bar of this width has room for everything beside the slider. */
private val OneRowFrom = 720.dp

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
    LazyColumn(Modifier.fillMaxSize().focusGroup(), state, end, verticalArrangement = Arrangement.spacedBy(2.dp)) {
        items(contents.rows, { it.text("key") }) { chapter ->
            val isCurrent = chapter.isTrue("current")
            ChapterRow(chapter, isCurrent, onChoose, if (isCurrent) Modifier.focusRequester(first) else Modifier)
        }
    }
}

/** The search in the open book: a field, and what it has of the words. The finds in sight are marked. */
@Composable
internal fun FindsInBook(
    search: BookSearch, list: LazyListState, onFind: (String) -> Unit, onChoose: (place: Item?) -> Unit, first: FocusRequester, end: PaddingValues,
) {
    val colors = BaanderTheme.colors
    WordsField(rememberTextFieldState(search.words), onFind, Modifier.padding(start = 16.dp, top = 4.dp, end = 8.dp), Modifier.focusRequester(first))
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
        items(search.finds, { it.text("key") }) { find -> FindRow(find, { onChoose(find.item("place")) }) }
    }
}

/** How the pages of every book look on this device. The choices stand beside each other, so that the page above them can be seen. */
@Composable
internal fun BookViewSheet(model: BookReaderModel, onDismiss: () -> Unit) {
    val book = model.book
    val view = book.view
    val choices = book.viewChoices
    val headings = book.viewHeadings
    Sheet(stringResource(R.string.reader_view), onDismiss) {
        Options(headings.pages, choices.pages, view.pages, { model.setView("pages", it) })
        if (!book.fixed) {
            Group(headings.size) {
                for (step in book.sizeSteps) Button(step.label, { model.setView("size", step.size) }, enabled = step.possible)
            }
            Options(headings.margins, choices.margins, view.margins, { model.setView("margins", it) })
            Options(headings.lines, choices.lines, view.lines, { model.setView("lines", it) })
        }
        Options(headings.paper, choices.paper, view.paper, { model.setView("paper", it) }) { Paper.of(it).swatch }
        if (!book.fixed) SwitchRow(headings.simple, view.simple, { model.setView("simple", it) }, Modifier.padding(start = 4.dp, top = 4.dp, end = 4.dp))
    }
}

/** Buttons that belong together, below their [title]. */
@Composable
private fun Group(title: String, modifier: Modifier = Modifier, buttons: @Composable () -> Unit) {
    val quiet = BaanderTheme.colors.mutedForeground
    Text(title, TextRole.BodySm, Modifier.padding(start = 12.dp, top = 12.dp, end = 12.dp, bottom = 4.dp), quiet, weight = 600, heading = true)
    FlowRow(modifier.padding(horizontal = 12.dp), Arrangement.spacedBy(8.dp), Arrangement.spacedBy(8.dp)) { buttons() }
}

@Composable
private fun Options(title: String, choices: List<Reader.ViewChoice>, chosen: String, onChoose: (String) -> Unit, swatchOf: (String) -> Color? = { null }) =
    Group(title, Modifier.selectableGroup()) {
        for ((value, label) in choices) OptionButton(label, value == chosen, { onChoose(value) }, swatch = swatchOf(value))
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
        return Sheet(note.title, model::closeNote) {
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
        { FloatingCard(note.title, { Button(note.goText, model::goToNote) }, using.over().readAsPart(3)) { NoteText(note, language) } },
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
