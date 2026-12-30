package app.baander.reading

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.tween
import androidx.compose.animation.fadeIn
import androidx.compose.animation.fadeOut
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.focusable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.areStatusBarsVisible
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.aspectRatio
import androidx.compose.foundation.layout.calculateEndPadding
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.ime
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.systemBarsIgnoringVisibility
import androidx.compose.foundation.layout.union
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.foundation.text.input.selectAll
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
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
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEvent
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.isAltPressed
import androidx.compose.ui.input.key.isCtrlPressed
import androidx.compose.ui.input.key.isMetaPressed
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.onPreviewKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.traversalIndex
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.sp
import app.baander.Notices
import app.baander.Page
import app.baander.Personal
import app.baander.R
import app.baander.core.WhileSeen
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.Button
import app.baander.design.Field
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.Radius
import app.baander.design.StepSlider
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.ToggleButton
import app.baander.design.below
import app.baander.design.rememberStepChoice
import app.baander.viewing.Controls
import app.baander.viewing.SystemBars
import app.baander.viewing.heightOf
import app.baander.viewing.keepsThere
import app.baander.viewing.rememberControls
import app.baander.viewing.rememberControlsTime
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.launch

/** An open issue in the whole window. Its controls and Android's bars go away while nobody uses them. */
@Composable
fun ReaderPage(page: Page.Reader, personal: Personal, onBack: () -> Unit) {
    var left by rememberSaveable { mutableStateOf<LeftPage?>(null) }
    val model = remember(page) { personal.reader(page, left) }
    val reader = model.reader
    WhileSeen(model, model::beSeen)
    if (reader.turned) LaunchedEffect(reader.page) { left = LeftPage(reader.page, System.currentTimeMillis()) }
    var window by remember { mutableStateOf(IntSize.Zero) }
    val pixels = LocalDensity.current.density
    var isSearching by rememberSaveable { mutableStateOf(false) }
    val isListOver = window.width / pixels < ListBesideFrom.value
    val beside = if (isSearching && reader.isReading && !isListOver) ListWidth + edgeAtEnd else 0.dp
    LaunchedEffect(model, window, pixels, beside) {
        if (window != IntSize.Zero) model.resize(window.width / pixels - beside.value, window.height / pixels, pixels)
    }
    // Android may have ended the app, and the core with the words.
    var words by rememberSaveable { mutableStateOf("") }
    if (reader.isReading) LaunchedEffect(model) { if (words != model.search.words) model.find(words) }
    Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background).onSizeChanged { window = it }) {
        when {
            reader.isReading -> OpenIssue(model, personal, isSearching, { isSearching = it }, isListOver, beside, onBack) {
                words = it
                model.find(it)
            }
            reader.status == "opening" -> Opening()
            else -> NoPages(model, onBack)
        }
    }
}

@OptIn(ExperimentalLayoutApi::class)
@Composable
private fun OpenIssue(
    model: ReaderModel,
    personal: Personal,
    isSearching: Boolean,
    onSearching: (Boolean) -> Unit,
    isListOver: Boolean,
    beside: Dp,
    onBack: () -> Unit,
    onFind: (String) -> Unit,
) {
    val reader = model.reader
    val isCovered = isSearching && isListOver
    var isUsingControls by remember { mutableStateOf(false) }
    val controls = rememberControls(staysFor = isUsingControls, rememberControlsTime(reader.controlsRest))
    val pages = remember { FocusRequester() }
    SystemBars(areGone = !controls.isShown && !isCovered)
    // A swipe from an edge of the screen brings Android's bars back, and they go away again with the controls.
    val areBarsThere = WindowInsets.areStatusBarsVisible
    LaunchedEffect(areBarsThere) { if (areBarsThere) controls.touch() }
    LaunchedEffect(model) { snapshotFlow { model.reader.taps }.drop(1).collect { controls.toggle() } }
    // The keys belong to the pages while neither a control nor the search has them, and once the search is closed.
    LaunchedEffect(controls.isShown) { if (!isSearching && !isUsingControls) pages.requestFocus() }
    LaunchedEffect(isSearching) { if (!isSearching) pages.requestFocus() }
    val list = rememberLazyListState()
    val scope = rememberCoroutineScope()
    BackHandler(reader.zoom > 1) { model.press("zoomReset") }
    BackHandler(isSearching) { onSearching(false) }
    Box(
        Modifier
            .fillMaxSize()
            .padding(end = beside)
            .below(isCovered)
            .onPreviewKeyEvent { event ->
                val bringsControls = event.key == Key.Tab && !controls.isShown
                if (bringsControls && event.type == KeyEventType.KeyDown) controls.touch()
                bringsControls
            }
            .onKeyEvent { event ->
                val name = nameOf(event) ?: return@onKeyEvent false
                if (event.type == KeyEventType.KeyDown) model.press(name)
                true
            },
    ) {
        ReaderStage(model, Modifier.fillMaxSize().readAsPart(1).focusRequester(pages).focusable(), onTouch = pages::requestFocus)
        var covered by remember { mutableStateOf(0.dp) }
        AnimatedVisibility(controls.isShown, Modifier.fillMaxSize(), fadeIn(fading), fadeOut(fading)) {
            Box(Modifier.onFocusChanged { isUsingControls = it.hasFocus }) {
                TopBar(model, isSearching, { onSearching(!isSearching) }, onBack, Modifier.align(Alignment.TopCenter).readAsPart(0).keepsThere(controls))
                TurnButton(model, controls, -1)
                TurnButton(model, controls, 1)
                BottomBar(
                    model,
                    onDone = pages::requestFocus,
                    Modifier.align(Alignment.BottomCenter).readAsPart(4).heightOf { covered = it }.keepsThere(controls),
                )
            }
        }
        Notices(
            personal,
            Modifier.align(Alignment.BottomCenter).padding(8.dp).padding(bottom = if (controls.isShown) covered else 0.dp).widthIn(max = 480.dp),
        )
    }
    if (isSearching) {
        Box(Modifier.fillMaxSize(), Alignment.CenterEnd) {
            ReaderSearchList(
                model.search,
                list,
                isListOver,
                onFind = {
                    onFind(it)
                    scope.launch { list.scrollToItem(0) }
                },
                onChoose = {
                    model.goTo(it)
                    if (isListOver) onSearching(false)
                },
                onClose = { onSearching(false) },
                if (isListOver) Modifier.fillMaxSize() else Modifier.fillMaxHeight().width(beside),
            )
        }
    }
}

/** The search has this place beside the pages in a window of this width, and lies over them in a narrower one. */
private val ListWidth = 320.dp
private val ListBesideFrom = 768.dp

/** What Android and the camera take of the window at the end of a line. */
private val edgeAtEnd: Dp
    @Composable get() = edges.asPaddingValues().calculateEndPadding(LocalLayoutDirection.current)

private val fading = tween<Float>(120, easing = EaseOut)

/** The pages lie below the bars, so their place on the screen does not say when a screen reader comes to them. */
private fun Modifier.readAsPart(number: Int) = semantics {
    isTraversalGroup = true
    traversalIndex = number.toFloat()
}

/** What a key means to the client core. One with a modifier belongs to Android. */
private fun nameOf(event: KeyEvent): String? = if (event.isCtrlPressed || event.isAltPressed || event.isMetaPressed) null else when (event.key) {
    Key.DirectionRight -> "right"
    Key.DirectionLeft -> "left"
    Key.DirectionDown -> "down"
    Key.DirectionUp -> "up"
    Key.PageDown, Key.Spacebar -> "pageDown"
    Key.PageUp -> "pageUp"
    Key.MoveHome -> "home"
    Key.MoveEnd -> "end"
    Key.Plus, Key.Equals, Key.NumPadAdd -> "zoomIn"
    Key.Minus, Key.NumPadSubtract -> "zoomOut"
    Key.Zero, Key.NumPad0 -> "zoomReset"
    else -> null
}

/** The edges of the window that Android's bars take while they are there, so that nothing moves when they come and go. */
internal val edges: WindowInsets
    @OptIn(ExperimentalLayoutApi::class)
    @Composable get() = WindowInsets.systemBarsIgnoringVisibility.union(WindowInsets.displayCutout).union(WindowInsets.ime)

@Composable
private fun TopBar(model: ReaderModel, isSearching: Boolean, onSearch: () -> Unit, onBack: () -> Unit, modifier: Modifier) {
    val reader = model.reader
    val colors = BaanderTheme.colors
    Row(
        modifier
            .fillMaxWidth()
            .background(colors.card)
            .drawBehind { drawRect(colors.border, Offset(0f, size.height - 1.dp.toPx()), Size(size.width, 1.dp.toPx())) }
            .windowInsetsPadding(edges.only(WindowInsetsSides.Top + WindowInsetsSides.Horizontal))
            .heightIn(min = 52.dp)
            .padding(start = 4.dp, end = 8.dp, bottom = 1.dp),
        Arrangement.spacedBy(4.dp),
        Alignment.CenterVertically,
    ) {
        IconButton(Lucide.ChevronLeft, stringResource(R.string.back), onBack)
        Column(Modifier.weight(1f)) {
            Text(reader.issue?.publication?.title.orEmpty(), TextRole.Body, weight = 600, cut = true, heading = true)
            val issue = reader.issue?.text("issueLine").orEmpty()
            if (issue.isNotEmpty()) Text(issue, TextRole.Caption, color = colors.mutedForeground, cut = true)
        }
        if (reader.twoPages) ToggleButton(stringResource(R.string.reader_shift_pairs), reader.shifted, model::shiftPairs)
        ToggleButton(stringResource(R.string.reader_fit_width), reader.fitsWidth, model::switchFit)
        IconButton(Lucide.Search, stringResource(R.string.reader_search), onSearch, on = isSearching)
    }
}

/** Turns to the page before with a [step] of -1, and to the next one with 1. */
@Composable
private fun BoxScope.TurnButton(model: ReaderModel, controls: Controls, step: Int) {
    val isNext = step > 0
    val shape = RoundedCornerShape(Radius.Md)
    val colors = BaanderTheme.colors
    Box(
        Modifier
            .align(if (isNext) Alignment.CenterEnd else Alignment.CenterStart)
            .windowInsetsPadding(edges.only(WindowInsetsSides.Horizontal))
            .padding(horizontal = 8.dp)
            .readAsPart(if (isNext) 3 else 2)
            .keepsThere(controls)
            .background(colors.card, shape)
            .border(1.dp, colors.border, shape),
    ) {
        IconButton(
            if (isNext) Lucide.ChevronRight else Lucide.ChevronLeft,
            stringResource(if (isNext) R.string.reader_next else R.string.reader_previous),
            { model.turn(step) },
            enabled = if (isNext) model.reader.after else model.reader.before,
        )
    }
}

/** The slider and the page field. While the slider is held both tell the page that it would open. */
@Composable
private fun BottomBar(model: ReaderModel, onDone: () -> Unit, modifier: Modifier) {
    val reader = model.reader
    val colors = BaanderTheme.colors
    val choice = rememberStepChoice(reader.page, reader.pageCount, model::goTo)
    Row(
        modifier
            .fillMaxWidth()
            .background(colors.card)
            .drawBehind { drawRect(colors.border, size = Size(size.width, 1.dp.toPx())) }
            .windowInsetsPadding(edges.only(WindowInsetsSides.Bottom + WindowInsetsSides.Horizontal))
            .padding(horizontal = 16.dp, vertical = 6.dp),
        Arrangement.spacedBy(16.dp, Alignment.End),
        Alignment.CenterVertically,
    ) {
        if (reader.pageCount > 1) {
            val held = choice.held
            val state = if (held == null) reader.shownText else stringResource(R.string.reader_page_of, held, reader.pageCount)
            StepSlider(choice, stringResource(R.string.reader_page), state, Modifier.weight(1f))
        }
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
            PageField(choice.shown, reader.pageCount, model::goTo, onDone)
            Text(stringResource(R.string.reader_of, reader.pageCount), TextRole.MonoSm)
        }
    }
}

/** Opens the page that is typed. Leaving the field counts as well, because the digits of a keyboard on the screen come without Enter. */
@Composable
private fun PageField(page: Int, count: Int, onChoose: (Int) -> Unit, onDone: () -> Unit) {
    val field = rememberTextFieldState("$page")
    var hasFocus by remember { mutableStateOf(false) }
    LaunchedEffect(page, hasFocus) { if (hasFocus) field.edit { selectAll() } else field.setTextAndPlaceCursorAtEnd("$page") }
    // As wide as the digits of the last page and the edges of the field.
    val width = with(LocalDensity.current) { (11 * "$count".length.coerceAtLeast(2)).sp.toDp() } + 34.dp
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

/** Why there are no pages. */
@Composable
private fun NoPages(model: ReaderModel, onBack: () -> Unit) {
    val reader = model.reader
    Column(Modifier.fillMaxSize().windowInsetsPadding(WindowInsets.safeDrawing)) {
        BackBar(null, onBack)
        Box(Modifier.weight(1f).fillMaxWidth(), Alignment.Center) {
            Column(
                Modifier.verticalScroll(rememberScrollState()).widthIn(max = 480.dp).padding(BaanderTheme.pageMargin),
                Arrangement.spacedBy(16.dp),
                Alignment.CenterHorizontally,
            ) {
                reader.issue?.let { Text(it.text("fullName"), TextRole.Title, align = TextAlign.Center, heading = true) }
                Text(reader.message, TextRole.Body, color = BaanderTheme.colors.destructive, align = TextAlign.Center)
                if (reader.mayRetry) {
                    val again = when {
                        !reader.busy -> R.string.try_again
                        reader.issue == null -> R.string.reader_opening
                        else -> R.string.reader_looking
                    }
                    Button(stringResource(again), model::retry, enabled = !reader.busy)
                }
            }
        }
    }
}
