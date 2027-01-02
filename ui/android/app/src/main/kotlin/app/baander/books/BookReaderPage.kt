package app.baander.books

import android.content.Context
import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.runtime.staticCompositionLocalOf
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.MotionDurationScale
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalUriHandler
import androidx.compose.ui.platform.UriHandler
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.Personal
import app.baander.R
import app.baander.core.Item
import app.baander.core.WhileSeen
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.Button
import app.baander.design.OnPaper
import app.baander.design.Question
import app.baander.design.Radius
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.Cover
import app.baander.reading.BarPlace
import app.baander.reading.NoPages
import app.baander.reading.NoteOffer
import app.baander.reading.OverPages
import app.baander.reading.PageCorners
import app.baander.reading.PanelPlace
import app.baander.reading.PanelTab
import app.baander.reading.PanelWidth
import app.baander.reading.Part
import app.baander.reading.ReaderBar
import app.baander.reading.ReaderFrame
import app.baander.reading.ReaderRoom
import app.baander.reading.ReaderTitle
import app.baander.reading.RibbonCorner
import app.baander.reading.edgeAtEnd
import app.baander.reading.edges
import app.baander.reading.edgesOfScreen
import app.baander.reading.isPanelOver
import app.baander.reading.readAsPart
import app.baander.start.ObstaclePage
import app.baander.start.PageAction
import kotlin.math.roundToInt
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.launch

/**
 * An open book in the whole window. Its controls and Android's bars go away while nobody uses them. [onBook] opens another one in
 * its place, and [onBooks] leads to all of them.
 */
@Composable
fun BookReaderPage(page: Page.BookReader, personal: Personal, onBook: (Page.BookReader) -> Unit, onBooks: () -> Unit, onBack: () -> Unit) {
    val drawing = LocalBookDrawing.current
    val context = LocalContext.current
    var problem by remember { mutableStateOf(drawing.problemOn(context)) }
    // Somebody may come back from the app store.
    WhileSeen(drawing) { problem = drawing.problemOn(context) }
    problem?.let { return OldBrowser(it, personal, onBack) }

    var hasReadOn by rememberSaveable { mutableStateOf(false) }
    val textSize = (LocalDensity.current.fontScale * 100).roundToInt()
    val model = remember(page) { personal.bookReader(page, hasReadOn, textSize) }
    val book = model.book
    WhileSeen(model, model::beSeen)
    LaunchedEffect(model, textSize) { model.followTextSize(textSize) }
    // The browser view learns of Android's "Remove animations" only when the app starts.
    LaunchedEffect(model) {
        val motion = currentCoroutineContext()[MotionDurationScale] ?: return@LaunchedEffect
        snapshotFlow { motion.scaleFactor == 0f }.collect(model::keepStill)
    }
    LaunchedEffect(book.turned) { if (book.turned) hasReadOn = true }
    // Android may have ended the app, and the core with the words. The core knows those that the place was found by.
    var words by rememberSaveable { mutableStateOf(page.words) }
    if (book.isReading) LaunchedEffect(model) {
        if (words != page.words) model.find(words)
        // A search can begin and end outside of its field, too.
        snapshotFlow { model.search.words }.drop(1).collect { words = it }
    }
    Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background)) {
        when {
            model.hasGivenUp -> NoPages(book.book?.title.orEmpty(), stringResource(R.string.book_engine_lost), stringResource(R.string.try_again), false, model::retry, onBack)
            book.isOpening || book.isReading -> OpenedBook(model, page, personal, { if (it.isEmpty()) onBooks() else onBook(Page.BookReader(it)) }, onBack)
            else -> {
                val again = stringResource(if (book.busy) R.string.book_opening else R.string.try_again).takeIf { book.mayRetry }
                NoPages(book.book?.title.orEmpty(), book.message, again, book.busy, model::retry, onBack)
            }
        }
    }
}

@Composable
private fun OpenedBook(model: BookReaderModel, page: Page.BookReader, personal: Personal, onBook: (String) -> Unit, onBack: () -> Unit) {
    val book = model.book
    val pixels = LocalDensity.current.density
    var window by remember { mutableStateOf(IntSize.Zero) }
    val width = (window.width / pixels).dp
    var openTab by rememberSaveable { mutableStateOf(PanelTab.Search.takeIf { page.listsFinds }) }
    var isChoosingView by rememberSaveable { mutableStateOf(false) }
    // The engine has yet to show something, and there is nothing to use the controls for.
    val isWaiting = !book.isReading || book.pages.isEmpty() && book.failedText.isEmpty()
    val isOver = isPanelOver(width)
    val beside = if (openTab != null && !isWaiting && !isOver) PanelWidth + edgeAtEnd else 0.dp
    val panel = PanelPlace(PanelTab.OfBook, openTab.takeUnless { isWaiting }, { openTab = it }, book.view.panel, isOver, beside)
    val bookmarks = rememberLazyListState()
    val finds = rememberLazyListState()
    val scope = rememberCoroutineScope()
    val inset = stageInset(hasPanel = beside > 0.dp)
    val room = ReaderRoom(width - beside, (window.height / pixels).dp)
    // The words end above the bar also where that grows with a large text. It never lets go of the room, which would move them.
    val expectedBar = expectedBarHeight(room)
    var bar by remember(expectedBar) { mutableStateOf(expectedBar) }
    val pagesWidth = width - beside - inset.left - inset.right
    val roomBelow = edgesOfScreen.asPaddingValues().calculateBottomPadding() - inset.bottom + bar + AboveBar
    LaunchedEffect(model, pagesWidth, roomBelow) { if (pagesWidth > 0.dp) model.resize(pagesWidth.value, roomBelow.value) }
    Box(Modifier.fillMaxSize().onSizeChanged { window = it }) {
        ReaderFrame(
            model,
            personal,
            room,
            panel,
            ReaderBar(book.bookmark.label, book.bookmark.set, R.string.book_search, R.string.book_panel, onView = { isChoosingView = true }).takeUnless { isWaiting },
            onBack,
            staysFor = isChoosingView || isWaiting || book.note != null || book.failedText.isNotEmpty(),
            isTyped = panel.tab == PanelTab.Search && model.search.words.isEmpty(),
            corners = cornersOf(book, inset),
            title = { ReaderTitle(book.book?.title.orEmpty(), book.book?.text("authorsText").orEmpty()) },
            pages = {
                BookStage(model, inset, it)
                if (isWaiting) Opening(book)
            },
            barPlace = { _, free -> book.selection?.let { BarPlace(it.box.inStage(this, inset, below = if (it.isHighlight) 0f else KNOB), emptyList(), free) } },
            waysOn = { _, _ -> },
            bottomBar = { _, modifier -> if (!isWaiting) PlaceBar(model, room, onBook, modifier) { if (it > bar + 1.dp) bar = it } },
            over = { free, onDone ->
                if (book.failedText.isNotEmpty()) FailedPart(book.failedText, model::retrySections)
                BackHandler(book.note != null, model::closeNote)
                BackHandler(book.enlarged != null, model::shrink)
                book.enlarged?.let { BackToPage(it.label, model::shrink) }
                book.note?.let { NoteOver(it, book.book?.text("language").orEmpty(), width < NoteBesideFrom, inset, free, model, onDone) }
            },
            isAlone = book.enlarged != null,
        ) { tab, onChosen, first, end ->
            val choose = { place: Item? ->
                model.goTo(place)
                onChosen()
            }
            when (tab) {
                PanelTab.Bookmarks -> MarksOfBook(model, personal.news, model.bookmarks, personal.books.marks, bookmarks, choose, first, end)
                PanelTab.Search -> FindsInBook(
                    model,
                    finds,
                    onFind = {
                        scope.launch {
                            // The same words again lead to the next find, which a panel over the pages would hide.
                            if (model.enterSearch(it)) onChosen() else finds.scrollToItem(0)
                        }
                    },
                    onChoose = {
                        model.goToFind(it)
                        onChosen()
                    },
                    first,
                    end,
                )
                else -> ContentsOfBook(model.contents, choose, first, end)
            }
        }
    }
    if (isChoosingView) BookViewSheet(model) { isChoosingView = false }
    book.link?.let { link ->
        val browser = LocalUriHandler.current
        val problem = stringResource(R.string.link_no_app)
        Question(link.title, link.address, link.confirm, {
            model.closeLink()
            browser.open(link.address) { personal.news.tell(problem, isError = true) }
        }, stringResource(R.string.cancel), model::closeLink)
    }
}

/** What is offered for a new bookmark hangs at its page in every layout, also where the corner is no button. */
private fun cornersOf(book: OpenBook, inset: StageInset): PageCorners {
    val corners = book.pages.mapIndexed { index, page ->
        RibbonCorner(index, page.bookmarked, page.bookmarkLabel, page.ribbonAtLeft, page.ribbonButton, isRepeated = page.noted == null && index == book.bookmark?.page) {
            page.sheetIn(this, inset)
        }
    }
    val offer = book.noteOffer
    val offered = corners.getOrNull(offer?.page ?: -1)
    return PageCorners(corners.filter { it.isButton }, if (offer == null || offered == null) null else NoteOffer(offered, offer.label, offer.rest))
}

/** Leads back from what is enlarged, at the lower edge where a thumb is. */
@Composable
private fun BoxScope.BackToPage(label: String, onBack: () -> Unit) = OnPaper {
    OverPages(Modifier.align(Alignment.BottomCenter).windowInsetsPadding(edges).padding(bottom = 16.dp).readAsPart(Part.OverPages).semantics { paneTitle = label }) { Button(label, onBack) }
}

/** Between the last line of a page and the bar below it. */
private val AboveBar = 8.dp

/** An engine puts the knobs of its handles below the last line of selected words, in dp. */
private const val KNOB = 16f

/** Where a box of the engine stands in the window, with so much more [below] it in dp. */
internal fun OpenBook.Box.inStage(density: Density, inset: StageInset, below: Float = 0f): Rect = with(density) {
    Rect(Offset(left.dp.toPx() + inset.left.toPx(), top.dp.toPx() + inset.top.toPx()), Size(width.dp.toPx(), (height + below).dp.toPx()))
}

internal fun UriHandler.open(address: String, onProblem: () -> Unit) = try {
    openUri(address)
} catch (_: IllegalArgumentException) {
    onProblem()
}

/** What is known of the book, until its pages are there. */
@Composable
private fun Opening(book: OpenBook) {
    val title = book.book?.title.orEmpty()
    // The empty sheet of the engine would shine through.
    Column(
        Modifier
            .fillMaxSize()
            .background(BaanderTheme.colors.background)
            .windowInsetsPadding(WindowInsets.safeDrawing)
            // Below the bar with the way back.
            .padding(top = 52.dp)
            .verticalScroll(rememberScrollState())
            .padding(horizontal = BaanderTheme.pageMargin, vertical = Space.Md),
        Arrangement.spacedBy(16.dp, Alignment.CenterVertically),
        Alignment.CenterHorizontally,
    ) {
        val cover = Modifier.widthIn(max = 200.dp).fillMaxWidth().aspectRatio(2f / 3).clip(RoundedCornerShape(Radius.Lg)).background(BaanderTheme.colors.card)
        Box(cover) { if (book.book != null) Cover(book.book.text("coverUrl"), title, whole = true) }
        if (title.isNotEmpty()) Text(title, TextRole.Title, align = TextAlign.Center, heading = true)
        Text(book.openingText, TextRole.Body, Modifier.semantics { liveRegion = LiveRegionMode.Polite }, BaanderTheme.colors.mutedForeground, align = TextAlign.Center)
    }
}

/** Why a part of the book that should be in sight is not, in the middle of the pages. */
@Composable
private fun BoxScope.FailedPart(message: String, onRetry: () -> Unit) = Column(
    Modifier
        .align(Alignment.Center)
        // Between the buttons that turn.
        .padding(horizontal = 64.dp)
        .widthIn(max = 360.dp)
        .background(BaanderTheme.colors.card, RoundedCornerShape(Radius.Lg))
        .pointerInput(Unit) {}
        .padding(16.dp)
        .readAsPart(Part.OverPages),
    Arrangement.spacedBy(16.dp),
    Alignment.CenterHorizontally,
) {
    Text(message, TextRole.Body, Modifier.semantics { liveRegion = LiveRegionMode.Polite }, BaanderTheme.colors.destructive, align = TextAlign.Center)
    Button(stringResource(R.string.try_again), onRetry)
}

/** What draws the pages of a book: the browser view of the device. A test draws them itself. */
interface BookDrawing {
    /** Why this device can show no book. */
    fun problemOn(context: Context): BrowserProblem?

    /** The pages of the open book over the whole place, by an engine that reports to the [model]. */
    @Composable
    fun Pages(model: BookReaderModel, modifier: Modifier)
}

val LocalBookDrawing = staticCompositionLocalOf<BookDrawing> { InBrowser }

/** What to do about a browser view that is missing or too old for books. */
@Composable
private fun OldBrowser(problem: BrowserProblem, personal: Personal, onBack: () -> Unit) {
    val stores = LocalUriHandler.current
    val noStore = stringResource(R.string.browser_no_store)
    Column(Modifier.fillMaxSize().windowInsetsPadding(WindowInsets.safeDrawing)) {
        BackBar(null, onBack)
        val isMissing = problem.version.isEmpty()
        ObstaclePage(
            stringResource(if (isMissing) R.string.browser_missing_title else R.string.browser_old_title),
            if (isMissing) stringResource(R.string.browser_missing_text) else stringResource(R.string.browser_old_text, problem.name, problem.version, OLDEST_BROWSER),
        ) {
            PageAction(stringResource(R.string.browser_store), { stores.open(storeAddress(problem.app)) { personal.news.tell(noStore, isError = true) } })
        }
    }
}
