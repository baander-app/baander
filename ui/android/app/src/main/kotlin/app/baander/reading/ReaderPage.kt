package app.baander.reading

import androidx.activity.compose.BackHandler
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.foundation.text.input.selectAll
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.roundToIntRect
import androidx.compose.ui.unit.sp
import app.baander.Page
import app.baander.Personal
import app.baander.R
import app.baander.core.WhileSeen
import app.baander.design.BaanderTheme
import app.baander.design.Field
import app.baander.design.StepSlider
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.rememberStepChoice
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.launch

/**
 * An open issue in the whole window. Its controls and Android's bars go away while nobody uses them. [onIssue] opens another one
 * in its place, and [onTitle] leads to all issues.
 */
@Composable
fun ReaderPage(page: Page.Reader, personal: Personal, onIssue: (Page.Reader) -> Unit, onTitle: (Page.Publication) -> Unit, onBack: () -> Unit) {
    var left by rememberSaveable { mutableStateOf<LeftPage?>(null) }
    val model = remember(page) { personal.reader(page, left) }
    val reader = model.reader
    WhileSeen(model, model::beSeen)
    if (reader.isReading) {
        LaunchedEffect(reader.page, reader.turned, reader.returnPage) {
            left = if (reader.turned || reader.returnPage > 0) LeftPage(reader.page, System.currentTimeMillis(), isLook = !reader.turned) else null
        }
    }
    var window by remember { mutableStateOf(IntSize.Zero) }
    val pixels = LocalDensity.current.density
    var openTab by rememberSaveable { mutableStateOf<PanelTab?>(null) }
    val tabs = PanelTab.of(reader)
    val isOver = isPanelOver((window.width / pixels).dp)
    val beside = if (openTab in tabs && reader.isReading && !isOver) PanelWidth + edgeAtEnd else 0.dp
    LaunchedEffect(model, window, pixels, beside) {
        if (window != IntSize.Zero) model.resize(window.width / pixels - beside.value, window.height / pixels, pixels)
    }
    // Android may have ended the app, and the core with the words. The core knows those that the page was found by.
    var words by rememberSaveable { mutableStateOf(page.words) }
    if (reader.isReading) LaunchedEffect(model) {
        if (words != page.words) model.find(words)
        // A search can begin and end outside of its field, too.
        snapshotFlow { model.search.words }.drop(1).collect { words = it }
    }
    val room = ReaderRoom((window.width / pixels).dp - beside, (window.height / pixels).dp)
    Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background).onSizeChanged { window = it }) {
        when {
            reader.isReading -> OpenIssue(model, personal, room, PanelPlace(tabs, openTab, { openTab = it }, reader.panel, isOver, beside), onIssue, onTitle, onBack)
            reader.status == "opening" -> Opening()
            else -> {
                val again = when {
                    !reader.busy -> R.string.try_again
                    reader.issue == null -> R.string.reader_opening
                    else -> R.string.reader_looking
                }
                NoPages(
                    reader.issue?.text("fullName").orEmpty(), reader.message, stringResource(again).takeIf { reader.mayRetry }, reader.busy, model::retry, onBack,
                )
            }
        }
    }
}

@Composable
private fun OpenIssue(
    model: ReaderModel, personal: Personal, room: ReaderRoom, panel: PanelPlace, onIssue: (Page.Reader) -> Unit, onTitle: (Page.Publication) -> Unit,
    onBack: () -> Unit,
) {
    val reader = model.reader
    var isChoosingView by rememberSaveable { mutableStateOf(false) }
    val found = rememberLazyListState()
    val bookmarks = rememberLazyListState()
    val scope = rememberCoroutineScope()
    val strip = rememberStripScroll(model)
    BackHandler(reader.zoom > 1 || reader.text != null, model::goToWholePage)
    val back = reader.returnLabel.takeIf { reader.returnPage > 0 }.orEmpty()
    // With a large text the way back would be cut in the bar.
    val isBackInBar = !room.isNarrow && !BaanderTheme.hasLargeText
    ReaderFrame(
        model,
        personal,
        room,
        panel,
        ReaderBar(
            reader.bookmark?.label.orEmpty(), reader.bookmark?.set == true, R.string.reader_search, R.string.reader_panel, onView = { isChoosingView = true },
        ),
        onBack,
        staysFor = isChoosingView,
        isTyped = panel.tab == PanelTab.Search && model.search.searchable && model.search.words.isEmpty(),
        corners = cornersOf(reader, strip),
        isText = reader.text != null,
        title = { ReaderTitle(reader.issue?.publication?.title.orEmpty(), reader.issue?.text("storyLine").orEmpty()) },
        pages = { place ->
            val text = reader.text
            if (text != null) return@ReaderFrame PagesAsText(model, text, place.above(), place.below(), place.hasBars(), place.modifier, place.onTouch)
            ReaderStage(model, strip, place.covered, place.free, place.modifier, place.onTouch, onOpen = {
                model.openHighlight(it)
                place.onAskBar()
            })
        },
        barPlace = { _, free ->
            reader.selection?.let { selection ->
                placeOf(selection.page, reader, strip.at)?.let { at -> BarPlace(selection.box.on(at), handlesOf(selection, at, free), free) }
            }
        },
        waysOn = { controls, modifier ->
            val finds = reader.findStrip?.takeUnless { isBackInBar }
            WaysOn(
                back.takeUnless { isBackInBar }.orEmpty(), model::goBack, controls, modifier, listOfNotNull(reader.previousIssue, reader.nextIssue), { onIssue(Page.Reader(it)) },
                reader.titleEnd, { onTitle(Page.Publication(it)) }, finds?.let { { FindStrip(it, model) } },
            )
        },
        bottomBar = { onDone, modifier -> BottomBar(model, room, back.takeIf { isBackInBar }, onDone, modifier) },
    ) { tab, onChosen, first, end ->
        val choose = { page: Int, mark: String? ->
            model.goTo(page, mark)
            onChosen()
        }
        when (tab) {
            PanelTab.Bookmarks -> IssueBookmarks(model, personal.news, personal.reading.marks, bookmarks, choose, first, end)
            PanelTab.Search -> ReaderSearchList(
                model,
                found,
                onFind = {
                    scope.launch {
                        // The same words again lead to the next find, which a panel over the pages would hide.
                        if (model.enterSearch(it)) onChosen() else found.scrollToItem(0)
                    }
                },
                onChoose = {
                    model.goToFind(it)
                    onChosen()
                },
                first,
                end,
            )
            else -> PageOverview(model, { choose(it, null) }, first, end)
        }
    }
    if (isChoosingView) ViewSheet(model) { isChoosingView = false }
}

/** What is offered for a new bookmark hangs at its page in every layout, also where the corner is no button. */
private fun cornersOf(reader: Reader, strip: StripScroll): PageCorners {
    if (reader.text != null) return PageCorners(emptyList(), null)
    val corners = reader.sheets.filter { it.side == 0 }.flatMap { it.pages }.map { page ->
        val isRepeated = page.noted == null && page.page == reader.bookmark?.page
        RibbonCorner(page.page, page.bookmarked, page.bookmarkLabel, page.ribbonAtLeft, page.ribbonButton, isRepeated) {
            placeOf(page.page, reader, strip.at)?.roundToIntRect() ?: IntRect.Zero
        }
    }
    val offer = reader.noteOffer
    val offered = corners.firstOrNull { it.number == offer?.page }
    return PageCorners(corners.filter { it.isButton }, if (offer == null || offered == null) null else NoteOffer(offered, offer.label, offer.rest))
}

/** The way back after a jump, the slider, the page field and what leads through the finds. While the slider is held, it and the field tell where it would lead. */
@Composable
private fun BottomBar(model: ReaderModel, room: ReaderRoom, back: String?, onDone: () -> Unit, modifier: Modifier) = LowerBar(room, modifier) {
    val reader = model.reader
    val choice = rememberStepChoice(reader.step, reader.stepCount, model::goToStep)
    var named by remember { mutableStateOf<NamedStep?>(null) }
    LaunchedEffect(model, choice.held) { named = choice.held?.let { model.nameStep(it) ?: named } }
    Row(
        Modifier.fillMaxWidth().padding(vertical = if (room.isLow) 0.dp else 6.dp), Arrangement.spacedBy(16.dp, Alignment.End), Alignment.CenterVertically,
    ) {
        if (reader.pageCount > 1) {
            // Its place stays free without a jump, so that the slider keeps its length below a finger.
            if (back != null) Box(Modifier.width(BackPlace)) { if (back.isNotEmpty()) WayBack(back, model::goBack) }
            StepSlider(choice, stringResource(R.string.reader_page), named?.shownText ?: reader.shownText, Modifier.weight(1f), mirrored = reader.rightToLeft)
        }
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
            PageField(named?.page ?: reader.page, named?.pageText ?: reader.pageText, reader, model::goTo, onDone)
            Text(stringResource(R.string.reader_of, reader.pageCount), TextRole.MonoSm)
        }
        if (back != null) reader.findStrip?.let { FindStrip(it, model) }
    }
}

/** "Back to page 120" fits in. */
private val BackPlace = 144.dp

/**
 * Says which pages are [shown], and opens the one that is typed in place of the [page]. Leaving the field counts as well, because
 * the digits of a keyboard on the screen come without Enter.
 */
@Composable
private fun PageField(page: Int, shown: String, reader: Reader, onChoose: (Int) -> Unit, onDone: () -> Unit) {
    val field = rememberTextFieldState(shown)
    var hasFocus by remember { mutableStateOf(false) }
    LaunchedEffect(page, shown, hasFocus) {
        field.setTextAndPlaceCursorAtEnd(if (hasFocus) "$page" else shown)
        if (hasFocus) field.edit { selectAll() }
    }
    // As wide as the digits of the last page, or of the last two, and the edges of the field.
    val digits = "${reader.pageCount}".length.coerceAtLeast(2)
    val count = if (reader.twoPages) 2 * digits + 1 else digits
    // Android enlarges large type less than small type, so the digits are counted after that.
    val width = with(LocalDensity.current) { 11.sp.toDp() } * count + 34.dp
    Field(
        field,
        stringResource(R.string.reader_page_number),
        Modifier.width(width).onFocusChanged {
            if (hasFocus && !it.isFocused) field.text.toString().toIntOrNull()?.let(onChoose)
            hasFocus = it.isFocused
        },
        showLabel = false,
        keyboardOptions = KeyboardOptions(keyboardType = KeyboardType.Number, imeAction = ImeAction.Go),
        onSubmit = onDone,
    )
}

/** An upright page of A4, because the issue's own sizes are not known yet. */
@Composable
private fun BoxScope.Opening() {
    val name = stringResource(R.string.reader_opening)
    val fits = Modifier.align(Alignment.Center).aspectRatio(210f / 297, matchHeightConstraintsFirst = false)
    Box(fits.background(BaanderTheme.colors.muted).semantics { contentDescription = name })
}
