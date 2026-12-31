package app.baander.reading

import androidx.activity.compose.BackHandler
import androidx.compose.animation.AnimatedVisibility
import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.animateDpAsState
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
import androidx.compose.foundation.layout.PaddingValues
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
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEvent
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.isAltPressed
import androidx.compose.ui.input.key.isCtrlPressed
import androidx.compose.ui.input.key.isMetaPressed
import androidx.compose.ui.input.key.isShiftPressed
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.onPreviewKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.traversalIndex
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Density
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
import app.baander.design.ButtonKind
import app.baander.design.Field
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.Radius
import app.baander.design.StepSlider
import app.baander.design.Text
import app.baander.design.TextRole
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

/** An open issue in the whole window. Its controls and Android's bars go away while nobody uses them. [onIssue] opens another one in its place. */
@Composable
fun ReaderPage(page: Page.Reader, personal: Personal, onIssue: (Page.Reader) -> Unit, onBack: () -> Unit) {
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
    // Android can have kept one that this issue does not offer.
    val tab = openTab?.takeIf { it in PanelTab.of(reader) }
    val isOver = window.width / pixels < PanelBesideFrom.value
    val beside = if (tab != null && reader.isReading && !isOver) PanelWidth + edgeAtEnd else 0.dp
    LaunchedEffect(model, window, pixels, beside) {
        if (window != IntSize.Zero) model.resize(window.width / pixels - beside.value, window.height / pixels, pixels)
    }
    // Android may have ended the app, and the core with the words. The core knows those that the page was found by.
    var words by rememberSaveable { mutableStateOf(page.words) }
    if (reader.isReading) LaunchedEffect(model) { if (words != page.words) model.find(words) }
    Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background).onSizeChanged { window = it }) {
        when {
            reader.isReading -> OpenIssue(model, personal, tab, { openTab = it }, isOver, beside, onIssue, onBack) {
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
    tab: PanelTab?,
    onTab: (PanelTab?) -> Unit,
    isOver: Boolean,
    beside: Dp,
    onIssue: (Page.Reader) -> Unit,
    onBack: () -> Unit,
    onFind: (String) -> Unit,
) {
    val reader = model.reader
    val isCovered = tab != null && isOver
    var isUsingControls by remember { mutableStateOf(false) }
    var isChoosingView by rememberSaveable { mutableStateOf(false) }
    val controls = rememberControls(staysFor = isUsingControls || isChoosingView, rememberControlsTime(reader.controlsRest))
    val pages = remember { FocusRequester() }
    SystemBars(areGone = !controls.isShown && !isCovered)
    // A swipe from an edge of the screen brings Android's bars back, and they go away again with the controls.
    val areBarsThere = WindowInsets.areStatusBarsVisible
    LaunchedEffect(areBarsThere) { if (areBarsThere) controls.touch() }
    LaunchedEffect(model) { snapshotFlow { model.reader.taps }.drop(1).collect { controls.toggle() } }
    // The way to the next issue is among them.
    LaunchedEffect(reader.after) { if (!reader.after) controls.touch() }
    var isUsingBar by remember { mutableStateOf(false) }
    var isOnPages by remember { mutableStateOf(false) }
    // The keys belong to the pages while neither a control nor the panel has them, and once the panel is closed.
    LaunchedEffect(controls.isShown) { if (tab == null && !isUsingControls && !isUsingBar) pages.requestFocus() }
    LaunchedEffect(tab == null) { if (tab == null) pages.requestFocus() }
    // Somebody has opened the panel, and nothing in it has the focus yet.
    var takesFocus by remember { mutableStateOf(false) }
    val open = { wanted: PanelTab? ->
        takesFocus = wanted != null
        onTab(wanted)
    }
    val openPanel = { open(if (tab == null || tab == PanelTab.Search) PanelTab.lastShown(reader.panel) else null) }
    val openSearch = { open(if (tab == PanelTab.Search) null else PanelTab.Search) }
    val close = { open(null) }
    val choose = { page: Int ->
        model.goTo(page)
        if (isOver) close()
    }
    val found = rememberLazyListState()
    val bookmarks = rememberLazyListState()
    val scope = rememberCoroutineScope()
    BackHandler(reader.zoom > 1) { model.press("zoomReset") }
    BackHandler(tab != null, close)
    val selection = reader.selection
    BackHandler((selection != null || reader.wordCursor) && !isCovered) { model.press("escape") }
    val haptics = LocalHapticFeedback.current
    val isSelecting = selection != null && !selection.isHighlight
    LaunchedEffect(isSelecting) { if (isSelecting && selection.handles && selection.moving) haptics.performHapticFeedback(HapticFeedbackType.LongPress) }
    LaunchedEffect(model) {
        var told = model.reader.notice.count
        snapshotFlow { model.reader.notice }.collect {
            if (it.count > told) personal.news.tell(it.text)
            told = it.count
        }
    }
    val bar = remember { FocusRequester() }
    val input = LocalInputModeManager.current
    // A key or a screen reader has asked for the bar, which comes once the selection is at rest. A finger has not, and what
    // somebody hears goes on.
    var isBarAsked by remember { mutableStateOf(false) }
    LaunchedEffect(model) { snapshotFlow { model.reader.barAsked }.drop(1).collect { isBarAsked = true } }
    val showsBar = selection != null && !selection.moving
    LaunchedEffect(isBarAsked, showsBar) {
        if (!isBarAsked || !showsBar) return@LaunchedEffect
        withFrameNanos {}
        // The focus of a screen reader follows that of the keys, which there is none of while the screen is touched.
        input.requestInputMode(InputMode.Keyboard)
        bar.requestFocus()
        isBarAsked = false
    }
    Box(
        Modifier.fillMaxSize().onKeyEvent { event ->
            val act = when (event.plainKey) {
                Key.B -> model::toggleBookmark
                Key.O -> openPanel
                Key.Backspace -> model::goBack
                else -> return@onKeyEvent false
            }
            if (event.type == KeyEventType.KeyDown && event.nativeKeyEvent.repeatCount == 0) act()
            true
        },
    ) {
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
                    val name = nameOf(event.plainKey) ?: return@onKeyEvent false
                    // From a highlight they lead back to the pages, which can be others then.
                    if (isOnPages) pages.requestFocus()
                    if (event.type == KeyEventType.KeyDown) model.press(name, extends = event.isShiftPressed && (selection != null || reader.wordCursor))
                    true
                },
        ) {
            var above by remember { mutableStateOf(0.dp) }
            var below by remember { mutableStateOf(0.dp) }
            val covered by animateDpAsState(if (controls.isShown) above else 0.dp, tween(120, easing = EaseOut))
            // The bars count as if they were always there, so that nothing moves when they come and go.
            val sides = edges.only(WindowInsetsSides.Horizontal)
            val direction = LocalLayoutDirection.current
            val free: Density.(IntSize) -> Rect = {
                Rect(sides.getLeft(this, direction).toFloat(), above.toPx(), (it.width - sides.getRight(this, direction)).toFloat(), it.height - below.toPx())
            }
            ReaderStage(
                model,
                { covered },
                free,
                Modifier.fillMaxSize().readAsPart(4).onFocusChanged { isOnPages = it.hasFocus }.focusRequester(pages).focusable(),
                onTouch = {
                    isBarAsked = false
                    pages.requestFocus()
                },
                onHover = controls::touch,
                onOpen = {
                    model.openHighlight(it)
                    isBarAsked = true
                },
            )
            AnimatedVisibility(controls.isShown, Modifier.fillMaxSize(), fadeIn(fading), fadeOut(fading)) {
                Box(Modifier.onFocusChanged { isUsingControls = it.hasFocus }) {
                    TopBar(
                        model, tab, openPanel, openSearch, { isChoosingView = true }, onBack,
                        Modifier.align(Alignment.TopCenter).readAsPart(0).heightOf { above = it }.keepsThere(controls),
                    )
                    // They would lie over the handles, which a finger needs now, and beside the bar.
                    if (selection == null) for (isLeft in listOf(true, false)) TurnButton(model, controls, isLeft)
                    Column(Modifier.align(Alignment.BottomCenter).heightOf { below = it }) {
                        WaysOn(model, controls, onIssue, Modifier.readAsPart(6))
                        BottomBar(model, onDone = pages::requestFocus, Modifier.readAsPart(7).keepsThere(controls))
                    }
                }
            }
            if (selection != null && showsBar) {
                // It loses the focus before it goes.
                DisposableEffect(Unit) {
                    onDispose {
                        if (isUsingBar) pages.requestFocus()
                        isUsingBar = false
                    }
                }
                val using = Modifier.onFocusChanged { if (it.hasFocus || model.reader.selection?.moving == false) isUsingBar = it.hasFocus }
                SelectionBar(model, personal.news, selection, bar, using.readAsPart(3)) { window ->
                    val at = placeOf(selection.page, reader) ?: return@SelectionBar null
                    val room = free(window)
                    BarPlace(selection.box.on(at), handlesOf(selection, at, room), room)
                }
            }
            if (!isCovered) Notices(personal, Modifier.align(Alignment.BottomCenter).noticePlace(if (controls.isShown) below else 0.dp).readAsPart(5))
        }
        if (tab != null) {
            ReaderPanel(
                PanelTab.of(reader),
                tab,
                {
                    if (it.key != null && it.key != reader.panel) model.setView("panel", it.key)
                    onTab(it)
                },
                isOver,
                takesFocus,
                isTyped = tab == PanelTab.Search && model.search.searchable && model.search.words.isEmpty(),
                onFocused = { takesFocus = false },
                close,
                if (isOver) Modifier.fillMaxSize() else Modifier.align(Alignment.CenterEnd).fillMaxHeight().width(beside),
            ) { first ->
                // It goes on below Android's bar, which is not always there.
                val end = PaddingValues(8.dp, 12.dp, 8.dp, 16.dp + edges.asPaddingValues().calculateBottomPadding())
                when (tab) {
                    PanelTab.Pages -> PageOverview(model, choose, first, end)
                    PanelTab.Bookmarks -> IssueBookmarks(model.bookmarks, personal.reading.marks, bookmarks, choose, first, end)
                    PanelTab.Search -> ReaderSearchList(
                        model.search,
                        found,
                        onFind = {
                            onFind(it)
                            scope.launch { found.scrollToItem(0) }
                        },
                        choose,
                        first,
                        end,
                    )
                }
            }
        }
        Spoken(reader.spoken, Modifier.align(Alignment.BottomStart).readAsPart(8))
        if (isCovered) Notices(personal, Modifier.align(Alignment.BottomCenter).noticePlace(edges.asPaddingValues().calculateBottomPadding()))
    }
    if (isChoosingView) ViewSheet(model) { isChoosingView = false }
}

/** The panel has this place beside the pages in a window of this width, and lies over them in a narrower one. */
private val PanelWidth = 320.dp
private val PanelBesideFrom = 768.dp

/** What Android and the camera take of the window at the end of a line. */
private val edgeAtEnd: Dp
    @Composable get() = edges.asPaddingValues().calculateEndPadding(LocalLayoutDirection.current)

private val fading = tween<Float>(120, easing = EaseOut)

private fun Modifier.noticePlace(above: Dp) = padding(8.dp).padding(bottom = above).widthIn(max = 480.dp)

/**
 * The pages lie below the bars, so their place on the screen does not say when a screen reader comes to them. What stands over
 * the middle of them comes first, because the highlights of a page follow it.
 */
internal fun Modifier.readAsPart(number: Int) = semantics {
    isTraversalGroup = true
    traversalIndex = number.toFloat()
}

/** A key with a modifier belongs to Android. */
private val KeyEvent.plainKey get() = key.takeUnless { isCtrlPressed || isAltPressed || isMetaPressed }

/** What a key on the pages means to the client core. */
private fun nameOf(key: Key?): String? = when (key) {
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
    Key.Enter, Key.NumPadEnter, Key.DirectionCenter -> "enter"
    else -> null
}

/** The edges of the window that Android's bars take while they are there, so that nothing moves when they come and go. */
internal val edges: WindowInsets
    @OptIn(ExperimentalLayoutApi::class)
    @Composable get() = WindowInsets.systemBarsIgnoringVisibility.union(WindowInsets.displayCutout).union(WindowInsets.ime)

@Composable
private fun TopBar(
    model: ReaderModel, tab: PanelTab?, onPanel: () -> Unit, onSearch: () -> Unit, onView: () -> Unit, onBack: () -> Unit, modifier: Modifier,
) {
    val reader = model.reader
    val colors = BaanderTheme.colors
    Row(
        modifier
            .fillMaxWidth()
            .background(colors.card)
            .drawBehind { drawRect(colors.border, Offset(0f, size.height - 1.dp.toPx()), Size(size.width, 1.dp.toPx())) }
            .windowInsetsPadding(edges.only(WindowInsetsSides.Top + WindowInsetsSides.Horizontal))
            .heightIn(min = 52.dp)
            .padding(start = 4.dp, end = 4.dp, bottom = 1.dp),
        verticalAlignment = Alignment.CenterVertically,
    ) {
        IconButton(Lucide.ChevronLeft, stringResource(R.string.back), onBack)
        Column(Modifier.weight(1f).padding(horizontal = 4.dp)) {
            Text(reader.issue?.publication?.title.orEmpty(), TextRole.Body, weight = 600, cut = true, heading = true)
            val issue = reader.issue?.text("storyLine").orEmpty()
            if (issue.isNotEmpty()) Text(issue, TextRole.Caption, color = colors.mutedForeground, cut = true)
        }
        reader.bookmark?.let { IconButton(Lucide.Bookmark, it.label, model::toggleBookmark, solid = it.set) }
        if (reader.offersSearch) IconButton(Lucide.Search, stringResource(R.string.reader_search), onSearch, on = tab == PanelTab.Search)
        IconButton(Lucide.PanelRight, stringResource(R.string.reader_panel), onPanel, on = tab == PanelTab.Pages || tab == PanelTab.Bookmarks)
        IconButton(Lucide.Settings2, stringResource(R.string.reader_view), onView)
    }
}

/** Above the lower bar: the way back after a jump at its start, and at its end the ways to the issues beside this one. */
@Composable
private fun WaysOn(model: ReaderModel, controls: Controls, onIssue: (Page.Reader) -> Unit, modifier: Modifier) {
    val reader = model.reader
    val neighbors = listOfNotNull(reader.previousIssue, reader.nextIssue)
    if (reader.returnPage == 0 && neighbors.isEmpty()) return
    val gap = Arrangement.spacedBy(8.dp)
    Layout(
        content = {
            Box { if (reader.returnPage > 0) WayOn(reader.returnLabel, controls, model::goBack) }
            Column(verticalArrangement = gap, horizontalAlignment = Alignment.End) {
                for (neighbor in neighbors) WayOn(neighbor.label, controls) { onIssue(Page.Reader(neighbor.issueId)) }
            }
        },
        modifier.fillMaxWidth().windowInsetsPadding(edges.only(WindowInsetsSides.Horizontal)).padding(8.dp),
    ) { ways, window ->
        val (back, on) = ways.map { it.measure(Constraints(maxWidth = window.maxWidth)) }
        // In a narrow window they stand below each other.
        val between = gap.spacing.roundToPx()
        val isRow = back.width + between + on.width <= window.maxWidth || back.width == 0 || on.width == 0
        val height = if (isRow) maxOf(back.height, on.height) else back.height + between + on.height
        layout(window.maxWidth, height) {
            back.placeRelative(0, if (isRow) height - back.height else 0)
            on.placeRelative(window.maxWidth - on.width, height - on.height)
        }
    }
}

@Composable
private fun WayOn(label: String, controls: Controls, onClick: () -> Unit) =
    OverPages(Modifier.keepsThere(controls)) { Button(label, onClick, kind = ButtonKind.Link) }

/** The surface of a button that lies over the pages. */
@Composable
private fun OverPages(modifier: Modifier, content: @Composable BoxScope.() -> Unit) {
    val shape = RoundedCornerShape(Radius.Md)
    Box(modifier.background(BaanderTheme.colors.card, shape).border(1.dp, BaanderTheme.colors.border, shape), content = content)
}

/** Turns to the page at its side of the window, which is the next one or the one before. */
@Composable
private fun BoxScope.TurnButton(model: ReaderModel, controls: Controls, isLeft: Boolean) {
    val turn = if (isLeft) model.reader.leftTurn else model.reader.rightTurn
    OverPages(
        Modifier
            .align(if (isLeft) Alignment.CenterStart else Alignment.CenterEnd)
            .windowInsetsPadding(edges.only(WindowInsetsSides.Horizontal))
            .padding(horizontal = 8.dp)
            .readAsPart(if (isLeft) 1 else 2)
            .keepsThere(controls),
    ) {
        IconButton(if (isLeft) Lucide.ChevronLeft else Lucide.ChevronRight, turn.label, { model.turn(turn.step) }, enabled = turn.possible)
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
            StepSlider(choice, stringResource(R.string.reader_page), state, Modifier.weight(1f), mirrored = reader.rightToLeft)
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
