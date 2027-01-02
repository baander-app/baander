package app.baander.reading

import androidx.activity.compose.BackHandler
import androidx.annotation.StringRes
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
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.ExperimentalLayoutApi
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.areStatusBarsVisible
import androidx.compose.foundation.layout.asPaddingValues
import androidx.compose.foundation.layout.calculateEndPadding
import androidx.compose.foundation.layout.calculateStartPadding
import androidx.compose.foundation.layout.displayCutout
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.ime
import androidx.compose.foundation.layout.offset
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.systemBarsIgnoringVisibility
import androidx.compose.foundation.layout.union
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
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
import androidx.compose.ui.input.pointer.PointerEventPass
import androidx.compose.ui.input.pointer.PointerEventType
import androidx.compose.ui.input.pointer.PointerInputScope
import androidx.compose.ui.input.pointer.PointerType
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.platform.LocalLayoutDirection
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.traversalIndex
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import app.baander.Notices
import app.baander.Personal
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.call
import app.baander.core.failing
import app.baander.core.perform
import app.baander.core.watch
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.BarButton
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.IconButton
import app.baander.design.InLowBar
import app.baander.design.LowBarHeight
import app.baander.design.Lucide
import app.baander.design.OnPaper
import app.baander.design.QuietButton
import app.baander.design.Radius
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.WordButton
import app.baander.design.below
import app.baander.design.drawRing
import app.baander.viewing.Controls
import app.baander.viewing.SystemBars
import app.baander.viewing.heightOf
import app.baander.viewing.isScreenReaderOn
import app.baander.viewing.keepsThere
import app.baander.viewing.rememberControls
import app.baander.viewing.rememberControlsTime
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.drop
import kotlinx.coroutines.launch
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

/** What the client core tells of every open reader, that of an issue as well as that of a book. */
interface OpenPages {
    /** What the buttons and a tap at the edges do. */
    val leftTurn: Reader.Turn
    val rightTurn: Reader.Turn
    val taps: Int
    val controlsRest: Long

    /** The words that somebody has selected, or a highlight whose bar is open. */
    val selection: Marked?

    /** The keys move a cursor among the words of the page. */
    val wordCursor: Boolean

    /** Counts how often a key has asked for the bar over the [selection]. */
    val barAsked: Int

    /** What a screen reader says, and what a notice tells, each time that it counts on. */
    val spoken: Reader.Told
    val notice: Reader.Told
    val highlightColors: List<Reader.ViewChoice>

    /** What leads through the finds of a search, while there are some. */
    val findStrip: Reader.FindStrip?

    /** "Your place could not be saved yet." */
    val placeProblem: String

    /** Counts the reasons for the controls to come back by themselves, such as the last page and a step to a find. */
    val wakes: Int
}

/** The words that somebody has selected, or a highlight whose bar is open. */
interface Marked {
    val isHighlight: Boolean

    /** A hand is changing it, and nothing should lie over the words. */
    val moving: Boolean

    /** That hand is a finger, which covers the words. */
    val handles: Boolean

    /** Those of a highlight. */
    val color: String
    val noteLabel: String
    val removable: Boolean

    /** Why these words cannot be highlighted. */
    val problemText: String
}

/** What somebody does with the pages of an open reader, whatever they are from. */
interface PagesModel {
    val pages: OpenPages
    val mouse: MouseOverPages
    val searches: LastSearches

    /** Whether something lies over all of the pages. The core counts no time that somebody looks at them meanwhile. */
    fun cover(isCovered: Boolean)
    fun turn(step: Int)

    /** What a key means, as the core names it. With Shift it [extends] the selected words. */
    fun press(key: String, extends: Boolean = false)

    /** Back to where the last jump began. */
    fun goBack()
    fun toggleBookmark()

    /** The ribbon at the corner of the page with this number: opens the note of its bookmark, or sets or removes one without a note. */
    fun pressRibbon(page: Int)

    /** Writes the note that is offered beside a new bookmark, or lets the offer go. */
    fun writeOfferedNote()
    fun endNoteOffer()

    /** Looks for these words. Without any the search and its strip end. */
    fun find(words: String)

    /** The same for words that somebody sends from the field. The same ones as before lead to the next find, which this answers with true. */
    suspend fun enterSearch(words: String): Boolean
    fun findSelected()

    /** To the next find, or with -1 to the one before. */
    fun stepFind(step: Int)

    /** All bookmarks and highlights as one text, with the sentence about its copy. */
    suspend fun marksText(): Item?

    /** What a finger can do on these pages. */
    suspend fun gestures(): Gestures?

    /** Which part of the panel comes first the next time, on this device. */
    fun keepTab(key: String)

    /** The words that are selected or highlighted, with the sentence about their copy. Null when they are gone. */
    suspend fun selectedText(): Item?

    /** Highlights the selected words, or gives the highlight that is open another color. */
    fun highlight(color: String)

    /** Has a note written for the selected words, which highlights them, or for the highlight that is open. */
    fun writeNote()
    fun removeHighlight()
}

/** What the client core makes of a mouse over the pages of an open issue or book. */
@Stable
class MouseOverPages(private val core: ClientCore, private val scope: CoroutineScope) {
    /** The side whose button for the turn it is near to, `left` or `right`, or nothing. */
    var near by mutableStateOf("")
        private set

    /** The page whose corner it is near to. */
    var corner by mutableStateOf<Int?>(null)
        private set

    /** Counts how often its way has asked for the controls. */
    var wakes by mutableIntStateOf(0)
        private set

    /** It is at this place of pages that are so wide and high, whose [corners] take a bookmark, all in dp. */
    fun move(x: Float, y: Float, width: Float, height: Float, corners: List<JsonObject>, time: Long) = ask {
        val answer = core.call<Item>("reader.pointer", "x" to x, "y" to y, "width" to width, "height" to height, "corners" to corners, "time" to time)
        near = answer.text("near")
        corner = answer.text("corner").toIntOrNull()
        if (answer.isTrue("wakes")) wakes++
    }

    fun leave() = ask {
        near = ""
        corner = null
        core.perform("reader.pointerLeft")
    }

    private fun ask(question: suspend () -> Unit) {
        scope.launch {
            try {
                question()
            } catch (_: ClientFailure) {
                // The core is on its way out, and the pages go with it.
            }
        }
    }
}

/** What somebody searched for in open issues and books on this device, the state `reader.lastSearches`. */
@Serializable
data class SearchesBefore(val title: String = "", val words: List<String> = emptyList(), val forgetText: String = "")

@Stable
class LastSearches(private val core: ClientCore, private val scope: CoroutineScope) {
    var before by mutableStateOf(SearchesBefore())
        private set

    suspend fun follow() = core.watch<SearchesBefore>("reader.lastSearches").failing { SearchesBefore() }.collect { before = it }

    fun forget() {
        scope.launch {
            try {
                core.perform("reader.forgetSearches")
            } catch (_: ClientFailure) {
                // They stay in the list, which says so.
            }
        }
    }
}

/** Asks the core for a text that it has at hand. Null when there is none any more. */
internal suspend fun ClientCore.textOrNull(name: String): Item? = try {
    call<Item>(name)
} catch (_: ClientFailure) {
    null
}

/** "Reading by touch", and what each movement of the [hand][Row.hand] does. */
@Serializable
data class Gestures(val title: String, val rows: List<Row>) {
    @Serializable
    data class Row(val hand: String, val effect: String)
}

internal suspend fun ClientCore.gesturesOn(kind: String, twoPages: Boolean): Gestures? = try {
    call<Gestures>("reader.gestures", "kind" to kind, "twoPages" to twoPages)
} catch (_: ClientFailure) {
    null
}

/** Whether a search has gone on to another find. */
internal suspend fun ClientCore.stepped(name: String, vararg parameters: Pair<String, Any?>): Boolean = try {
    call<Item>(name, *parameters).isTrue("stepped")
} catch (_: ClientFailure) {
    false
}

/** Tells the [mouse] of every movement with its button up, and where the [corners] are in pages of this width. */
@Composable
private fun Modifier.followedBy(mouse: MouseOverPages, corners: Density.(width: Int) -> List<JsonObject>): Modifier {
    val current by rememberUpdatedState(corners)
    return pointerInput(mouse) { follow(mouse) { current(size.width) } }
}

private suspend fun PointerInputScope.follow(mouse: MouseOverPages, corners: () -> List<JsonObject>) {
    awaitPointerEventScope {
        while (true) {
            val event = awaitPointerEvent(PointerEventPass.Initial)
            val change = event.changes.firstOrNull { it.type == PointerType.Mouse } ?: continue
            if (event.type == PointerEventType.Exit) {
                mouse.leave()
            } else if (!change.pressed && !change.previousPressed) {
                val (x, y) = change.position
                mouse.move(x.toDp().value, y.toDp().value, size.width.toDp().value, size.height.toDp().value, corners(), change.uptimeMillis)
            }
        }
    }
}

/** The room of the pages of an open reader, beside the panel where that takes some. */
internal class ReaderRoom(width: Dp, height: Dp) {
    /** Below this width the lower bar has no room for everything in one row. */
    val isNarrow = width < 720.dp

    /** From here on what can be done with selected words is said in words. */
    val hasWords = width >= 480.dp

    /** As on a phone that is held sideways. Both bars are lower then, and have one row. */
    val isLow = height > 0.dp && height < 480.dp
}

/**
 * The panel of an open reader: its [tabs], the open [tab] and the one that was open [last] on this device. It lies over the
 * pages, which [isOver] says, or takes so much room [beside] them.
 */
internal class PanelPlace(
    val tabs: List<PanelTab>, private val wanted: PanelTab?, val onTab: (PanelTab?) -> Unit, val last: String, val isOver: Boolean, val beside: Dp,
) {
    // Android can have kept one that this reader does not offer.
    val tab get() = wanted?.takeIf { it in tabs }
}

/** What is in the upper bar beside the title and the way back: the names of its buttons. Before the pages are there it is nothing. */
internal class ReaderBar(val bookmark: String, val isBookmarked: Boolean, @param:StringRes val search: Int, @param:StringRes val panel: Int, val onView: () -> Unit)

/** What belongs to the corners of the pages in sight: the ribbons that are [buttons][corners], and what is [offered] beside a new bookmark. */
internal class PageCorners(val corners: List<RibbonCorner>, val offered: NoteOffer?)

/** The place of the pages below everything else, and what they tell the frame around them. */
internal class PagesPlace(
    val modifier: Modifier,
    /** The bar over the upper edge lies over so much of them. */
    val covered: () -> Dp,
    /** What both bars take while they are there. */
    val above: () -> Dp,
    val below: () -> Dp,
    val hasBars: () -> Boolean,
    /** What the bars and the edges of the screen leave free of a window. */
    val free: Density.(IntSize) -> Rect,
    /** A finger has begun something on the pages. */
    val onTouch: () -> Unit,
    /** Somebody without a finger has opened a highlight. */
    val onAskBar: () -> Unit,
)

/**
 * An open reader in the whole window: its [pages], the bars and buttons over them that go away while nobody uses them, the
 * panel, and what is told. The controls stay while [staysFor] is true, and are away while the pages have the window to
 * [themselves][isAlone]. Something that is [over] the pages for a while gives the focus back to them.
 */
@OptIn(ExperimentalLayoutApi::class)
@Composable
internal fun ReaderFrame(
    model: PagesModel,
    personal: Personal,
    room: ReaderRoom,
    panel: PanelPlace,
    bar: ReaderBar?,
    onBack: () -> Unit,
    staysFor: Boolean,
    isTyped: Boolean,
    corners: PageCorners,
    title: @Composable () -> Unit,
    pages: @Composable (PagesPlace) -> Unit,
    barPlace: Density.(window: IntSize, free: Rect) -> BarPlace?,
    waysOn: @Composable (Controls, Modifier) -> Unit,
    bottomBar: @Composable (onDone: () -> Unit, Modifier) -> Unit,
    over: @Composable BoxScope.(free: Density.(IntSize) -> Rect, onDone: () -> Unit) -> Unit = { _, _ -> },
    isAlone: Boolean = false,
    isText: Boolean = false,
    panelContent: @Composable ColumnScope.(tab: PanelTab, onChosen: () -> Unit, first: FocusRequester, end: PaddingValues) -> Unit,
) {
    val shown = model.pages
    val tab = panel.tab
    val isCovered = tab != null && panel.isOver
    DisposableEffect(model, isCovered) {
        if (isCovered) model.cover(true)
        onDispose { if (isCovered) model.cover(false) }
    }
    var isUsingControls by remember { mutableStateOf(false) }
    val controls = rememberControls(staysFor = isUsingControls || staysFor, rememberControlsTime(shown.controlsRest))
    val place = remember { FocusRequester() }
    val showsControls = controls.isShown && !isAlone
    SystemBars(areGone = !showsControls && !isCovered)
    // A swipe from an edge of the screen brings Android's bars back, and they go away again with the controls.
    val areBarsThere = WindowInsets.areStatusBarsVisible
    LaunchedEffect(areBarsThere) { if (areBarsThere) controls.touch() }
    LaunchedEffect(model) { snapshotFlow { model.pages.taps }.drop(1).collect { controls.toggle() } }
    LaunchedEffect(shown.wakes) { if (shown.wakes > 0) controls.touch() }
    LaunchedEffect(model) { snapshotFlow { model.mouse.wakes }.drop(1).collect { controls.touch() } }
    var isUsingBar by remember { mutableStateOf(false) }
    var isOnPages by remember { mutableStateOf(false) }
    // A key has brought the focus to the pages, and somebody has neither read on nor pressed anything since.
    var isByKey by remember { mutableStateOf(false) }
    // The keys belong to the pages while neither a control nor the panel has them, and once the panel is closed.
    var isUsingOffer by remember { mutableStateOf(false) }
    // Pages and their text are different nodes, and the focus goes with the one that had it.
    LaunchedEffect(showsControls, isText) { if (tab == null && !isUsingControls && !isUsingBar && !isUsingOffer) place.requestFocus() }
    LaunchedEffect(tab == null) { if (tab == null) place.requestFocus() }
    // Somebody has opened the panel, and nothing in it has the focus yet.
    var takesFocus by remember { mutableStateOf(false) }
    val input = LocalInputModeManager.current
    val open = { wanted: PanelTab? ->
        takesFocus = wanted != null
        // The focus goes back to the pages.
        if (wanted == null && input.inputMode == InputMode.Keyboard) isByKey = true
        panel.onTab(wanted)
    }
    val openPanel = { open(if (tab == null || tab == PanelTab.Search) panel.tabs.lastShown(panel.last) else null) }
    val openSearch = { open(if (tab == PanelTab.Search) null else PanelTab.Search) }
    val close = { open(null) }
    val offersSearch = PanelTab.Search in panel.tabs && bar != null
    BackHandler(tab != null, close)
    val selection = shown.selection
    BackHandler((selection != null || shown.wordCursor) && !isCovered) { model.press("escape") }
    val haptics = LocalHapticFeedback.current
    val isSelecting = selection != null && !selection.isHighlight
    LaunchedEffect(isSelecting) { if (isSelecting && selection.handles && selection.moving) haptics.performHapticFeedback(HapticFeedbackType.LongPress) }
    LaunchedEffect(model) {
        var told = model.pages.notice.count
        snapshotFlow { model.pages.notice }.collect {
            if (it.count > told) personal.news.tell(it.text)
            told = it.count
        }
    }
    val buttons = remember { FocusRequester() }
    // Nobody types what they have selected.
    val searchSelected = {
        model.findSelected()
        takesFocus = input.inputMode == InputMode.Keyboard
        panel.onTab(PanelTab.Search)
    }
    // A key or a screen reader has asked for the bar, which comes once the selection is at rest. A finger has not, and what
    // somebody hears goes on.
    var isBarAsked by remember { mutableStateOf(false) }
    LaunchedEffect(model) { snapshotFlow { model.pages.barAsked }.drop(1).collect { isBarAsked = true } }
    val showsBar = selection != null && !selection.moving
    LaunchedEffect(isBarAsked, showsBar) {
        if (!isBarAsked || !showsBar) return@LaunchedEffect
        withFrameNanos {}
        // The focus of a screen reader follows that of the keys, which there is none of while the screen is touched.
        input.requestInputMode(InputMode.Keyboard)
        buttons.requestFocus()
        isBarAsked = false
    }
    var above by remember { mutableStateOf(0.dp) }
    var below by remember { mutableStateOf(0.dp) }
    Box(
        Modifier.fillMaxSize().onKeyEvent { event ->
            val strip = shown.findStrip
            val isFree = tab == null && selection == null && !shown.wordCursor && !isAlone
            val act = when (event.plainKey) {
                Key.B -> model::toggleBookmark
                Key.O -> openPanel
                Key.Backspace -> model::goBack
                Key.F3 -> if (strip == null) return@onKeyEvent false else ({ model.stepFind(if (event.isShiftPressed) -1 else 1) })
                // Otherwise it is Android's for the way back.
                Key.Escape -> if (strip == null || !isFree) return@onKeyEvent false else ({ model.find("") })
                else -> if (offersSearch && event.key == Key.F && event.isCtrlPressed) ({ open(PanelTab.Search) }) else return@onKeyEvent false
            }
            if (event.type == KeyEventType.KeyDown && event.nativeKeyEvent.repeatCount == 0 && bar != null) act()
            true
        },
    ) {
        Box(
            Modifier
                .fillMaxSize()
                .padding(end = panel.beside)
                .followedBy(model.mouse) { width -> corners.corners.mapNotNull { it.placeIn(this, width, above) } }
                .below(isCovered)
                .onPreviewKeyEvent { event ->
                    if (event.key == Key.Tab) isByKey = true
                    val bringsControls = event.key == Key.Tab && !showsControls && !isAlone
                    if (bringsControls && event.type == KeyEventType.KeyDown) controls.touch()
                    bringsControls
                }
                .onKeyEvent { event ->
                    val name = nameOf(event.plainKey) ?: return@onKeyEvent false
                    // From a highlight they lead back to the pages, which can be others then.
                    if (isOnPages) place.requestFocus()
                    // The key that closed the panel comes up here.
                    if (event.type != KeyEventType.KeyDown) return@onKeyEvent true
                    if (name != "enter") isByKey = false
                    model.press(name, extends = event.isShiftPressed && (selection != null || shown.wordCursor))
                    true
                },
        ) {
            val covered by animateDpAsState(if (showsControls) above else 0.dp, tween(120, easing = EaseOut))
            // The bars count as if they were always there, so that nothing moves when they come and go.
            val sides = edges.only(WindowInsetsSides.Horizontal)
            val direction = LocalLayoutDirection.current
            val free: Density.(IntSize) -> Rect = {
                Rect(sides.getLeft(this, direction).toFloat(), above.toPx(), (it.width - sides.getRight(this, direction)).toFloat(), it.height - below.toPx())
            }
            pages(
                PagesPlace(
                    Modifier.fillMaxSize().readAsPart(Part.Pages).onFocusChanged { isOnPages = it.hasFocus }.focusRequester(place).focusable(),
                    { covered },
                    { above },
                    { below },
                    { showsControls },
                    free,
                    onTouch = {
                        isBarAsked = false
                        isByKey = false
                        place.requestFocus()
                    },
                    onAskBar = { isBarAsked = true },
                ),
            )
            corners.offered?.let { offer ->
                val write = {
                    // The button goes with its press, and the focus would go with it.
                    place.requestFocus()
                    model.writeOfferedNote()
                }
                OnPaper { NoteOfferButton(offer, above, write, model::endNoteOffer, Modifier.readAsPart(Part.Offer).onFocusChanged { isUsingOffer = it.hasFocus }) }
                // A key has turned the page away from it.
                DisposableEffect(Unit) {
                    onDispose {
                        if (isUsingOffer) place.requestFocus()
                        isUsingOffer = false
                    }
                }
            }
            AnimatedVisibility(showsControls, Modifier.fillMaxSize(), fadeIn(fading), fadeOut(fading)) {
                Box(Modifier.onFocusChanged { isUsingControls = it.hasFocus }) {
                    TopBar(
                        model, room, panel, bar, openPanel, openSearch, onBack,
                        Modifier.align(Alignment.TopCenter).readAsPart(Part.UpperBar).heightOf { above = it }.keepsThere(controls),
                        title,
                    )
                    // They would lie over the handles, which a finger needs now, and beside the bar.
                    if (selection == null && bar != null) OnPaper {
                        val isHeard = isScreenReaderOn()
                        if (!isText) {
                            TurnButton(shown.leftTurn, model::turn, controls, isLeft = true, isAsked = isHeard || model.mouse.near == "left")
                            TurnButton(shown.rightTurn, model::turn, controls, isLeft = false, isAsked = isHeard || model.mouse.near == "right")
                        }
                        RibbonButtons(corners.corners, model.mouse.corner, { covered }, model::pressRibbon, controls, Modifier.readAsPart(Part.Ribbons))
                    }
                    Column(Modifier.align(Alignment.BottomCenter).heightOf { below = it }) {
                        OnPaper { waysOn(controls, Modifier.readAsPart(Part.WaysOn)) }
                        if (shown.placeProblem.isNotEmpty()) PlaceNotSaved(shown.placeProblem, Modifier.readAsPart(Part.Problem))
                        bottomBar(place::requestFocus, Modifier.readAsPart(Part.LowerBar).keepsThere(controls))
                    }
                }
            }
            if (selection != null && showsBar) {
                // It loses the focus before it goes.
                DisposableEffect(Unit) {
                    onDispose {
                        if (isUsingBar) place.requestFocus()
                        isUsingBar = false
                    }
                }
                val using = Modifier.onFocusChanged { if (it.hasFocus || model.pages.selection?.moving == false) isUsingBar = it.hasFocus }
                SelectionBar(model, personal.news, selection, stringResource(bar?.search ?: R.string.reader_search), searchSelected, room.hasWords, buttons, using.readAsPart(Part.OverPages)) { window ->
                    barPlace(window, free(window))
                }
            }
            // Nothing else tells that the keys belong to the pages.
            if (isByKey && isOnPages) PagesRing()
            over(free, place::requestFocus)
            if (!isCovered) Notices(personal, Modifier.align(Alignment.BottomCenter).noticePlace(if (showsControls) below else 0.dp).readAsPart(Part.Notice))
        }
        if (tab != null) {
            ReaderPanel(
                panel.tabs,
                tab,
                {
                    if (it.key != null && it.key != panel.last) model.keepTab(it.key)
                    // Whoever goes to the search wants to type.
                    if (it == PanelTab.Search) takesFocus = true
                    panel.onTab(it)
                },
                panel.isOver,
                takesFocus,
                isTyped,
                onFocused = { takesFocus = false },
                close,
                if (panel.isOver) Modifier.fillMaxSize() else Modifier.align(Alignment.CenterEnd).fillMaxHeight().width(panel.beside),
            ) { first ->
                // It goes on below Android's bar, which is not always there.
                val end = PaddingValues(8.dp, 12.dp, 8.dp, 16.dp + edges.asPaddingValues().calculateBottomPadding())
                panelContent(tab, { if (panel.isOver) close() }, first, end)
            }
        }
        Spoken(shown.spoken, Modifier.align(Alignment.BottomStart).readAsPart(Part.Spoken))
        if (isCovered) Notices(personal, Modifier.align(Alignment.BottomCenter).noticePlace(edges.asPaddingValues().calculateBottomPadding()))
    }
}

/** The panel has this place beside the pages of a reader of this width, which keep 560 dp then. */
internal val PanelWidth = 320.dp
private val PanelBesideFrom = 880.dp

/** Whether the panel lies over the pages of a reader that is [width] wide. What its edges take is no room for either. */
@Composable
internal fun isPanelOver(width: Dp): Boolean {
    val sides = edges.asPaddingValues()
    val direction = LocalLayoutDirection.current
    return width - sides.calculateStartPadding(direction) - sides.calculateEndPadding(direction) < PanelBesideFrom
}

/** What Android and the camera take of the window at the end of a line. */
internal val edgeAtEnd: Dp
    @Composable get() = edges.asPaddingValues().calculateEndPadding(LocalLayoutDirection.current)

private val fading = tween<Float>(120, easing = EaseOut)

private fun Modifier.noticePlace(above: Dp) = padding(8.dp).padding(bottom = above).widthIn(max = 480.dp)

/**
 * The parts of an open reader as a screen reader goes through them. The pages lie below the others, so their place on the
 * screen does not say when it comes to them. What stands over them comes first, because the highlights of a page follow it.
 */
internal enum class Part { UpperBar, Ribbons, Offer, LeftTurn, RightTurn, OverPages, Pages, Notice, WaysOn, Problem, LowerBar, Spoken }

internal fun Modifier.readAsPart(part: Part) = readAsPart(part.ordinal)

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
    @Composable get() = edgesOfScreen.union(WindowInsets.ime)

/** The same without the keyboard, which comes and goes over the pages. */
internal val edgesOfScreen: WindowInsets
    @OptIn(ExperimentalLayoutApi::class)
    @Composable get() = WindowInsets.systemBarsIgnoringVisibility.union(WindowInsets.displayCutout)

@Composable
private fun TopBar(
    model: PagesModel, room: ReaderRoom, panel: PanelPlace, bar: ReaderBar?, onPanel: () -> Unit, onSearch: () -> Unit, onBack: () -> Unit, modifier: Modifier,
    title: @Composable () -> Unit,
) {
    val colors = BaanderTheme.colors
    val place = modifier
        .fillMaxWidth()
        .background(colors.card)
        .drawBehind { drawRect(colors.border, Offset(0f, size.height - 1.dp.toPx()), Size(size.width, 1.dp.toPx())) }
        .windowInsetsPadding(edges.only(WindowInsetsSides.Top + WindowInsetsSides.Horizontal))
    val content = @Composable { inside: Modifier ->
        Row(inside.padding(horizontal = 4.dp), verticalAlignment = Alignment.CenterVertically) {
            IconButton(Lucide.ChevronLeft, stringResource(R.string.back), onBack)
            Column(Modifier.weight(1f).padding(horizontal = 4.dp)) { title() }
            if (bar != null) ReaderButtons(model, room, panel, bar, onPanel, onSearch)
        }
    }
    if (room.isLow) InLowBar(isAtTop = true) { content(place.heightIn(min = LowBarHeight)) } else content(place.heightIn(min = 52.dp).padding(bottom = 1.dp))
}

/** Those at the end of the upper bar: words where the panel has its place beside the pages, and otherwise icons. */
@Composable
private fun ReaderButtons(model: PagesModel, room: ReaderRoom, panel: PanelPlace, bar: ReaderBar, onPanel: () -> Unit, onSearch: () -> Unit) {
    val tab = panel.tab
    val isOnList = tab != null && tab != PanelTab.Search
    val offersSearch = PanelTab.Search in panel.tabs
    if (bar.bookmark.isNotEmpty()) IconButton(Lucide.Bookmark, bar.bookmark, model::toggleBookmark, solid = bar.isBookmarked)
    val search = stringResource(bar.search)
    val view = stringResource(R.string.reader_view)
    if (!panel.isOver) {
        if (offersSearch) WordButton(stringResource(PanelTab.Search.title), search, onSearch, on = tab == PanelTab.Search)
        WordButton(stringResource(panel.tabs.first().title), stringResource(bar.panel), onPanel, on = isOnList)
        WordButton(view, view, bar.onView)
    } else {
        // In narrow pages the title needs the room, and the search is a tab of the panel.
        if (offersSearch && !room.isNarrow) IconButton(Lucide.Search, search, onSearch, on = tab == PanelTab.Search)
        IconButton(Lucide.PanelRight, stringResource(bar.panel), onPanel, on = isOnList)
        IconButton(Lucide.Settings2, view, bar.onView)
    }
}

/** What is read, and in a line below it a part of that or its author. */
@Composable
internal fun ReaderTitle(title: String, line: String) {
    Text(title, TextRole.Body, weight = 600, cut = true, heading = true)
    if (line.isNotEmpty()) Text(line, TextRole.Caption, color = BaanderTheme.colors.mutedForeground, cut = true)
}

/**
 * Above the lower bar: the way [back] after a jump at its start, and at its end the ways to the issues beside this one, or that
 * none [follows][end]. What leads through the [finds] of a search stands below that, on the bar.
 */
@Composable
internal fun WaysOn(
    back: String, onReturn: () -> Unit, controls: Controls, modifier: Modifier, neighbors: List<Reader.Neighbor>, onIssue: (String) -> Unit,
    end: Reader.TitleEnd?, onTitle: (String) -> Unit, finds: (@Composable () -> Unit)?,
) = Column(
    modifier.fillMaxWidth().windowInsetsPadding(edges.only(WindowInsetsSides.Horizontal)).padding(horizontal = 8.dp),
    horizontalAlignment = Alignment.End,
) {
    val hasOffers = neighbors.isNotEmpty() || end != null
    if (back.isNotEmpty() || hasOffers) {
        BackAndOffers({ if (back.isNotEmpty()) WayOn(back, controls, onReturn) }) {
            for (neighbor in neighbors) WayOn(neighbor.label, controls) { onIssue(neighbor.issueId) }
            if (end != null) EndOfTitle(end, controls, onTitle)
        }
    }
    if (finds != null) OverPages(Modifier.padding(bottom = 8.dp).keepsThere(controls)) { finds() }
}

@Composable
private fun BackAndOffers(back: @Composable () -> Unit, offers: @Composable () -> Unit) {
    val gap = Arrangement.spacedBy(8.dp)
    Layout(
        content = {
            Box { back() }
            Column(verticalArrangement = gap, horizontalAlignment = Alignment.End) { offers() }
        },
        Modifier.fillMaxWidth().padding(vertical = 8.dp),
    ) { ways, window ->
        val (first, on) = ways.map { it.measure(Constraints(maxWidth = window.maxWidth)) }
        // In a narrow window they stand below each other.
        val between = gap.spacing.roundToPx()
        val isRow = first.width + between + on.width <= window.maxWidth || first.width == 0 || on.width == 0
        val height = if (isRow) maxOf(first.height, on.height) else first.height + between + on.height
        layout(window.maxWidth, height) {
            first.placeRelative(0, if (isRow) height - first.height else 0)
            on.placeRelative(window.maxWidth - on.width, height - on.height)
        }
    }
}

/** What the last page of the newest issue says, with the way to all others. */
@Composable
private fun EndOfTitle(end: Reader.TitleEnd, controls: Controls, onTitle: (String) -> Unit) = OverPages(Modifier.keepsThere(controls)) {
    val way = @Composable { Button(end.label, { onTitle(end.publicationId) }, kind = ButtonKind.Link) }
    // The button has room of its own at both sides.
    if (BaanderTheme.hasLargeText) Column {
        Text(end.text, TextRole.BodySm, Modifier.padding(start = 20.dp, top = 12.dp, end = 20.dp))
        way()
    } else Row(verticalAlignment = Alignment.CenterVertically) {
        Text(end.text, TextRole.BodySm, Modifier.weight(1f, fill = false).padding(start = 20.dp, top = 8.dp, bottom = 8.dp))
        way()
    }
}

@Composable
private fun WayOn(label: String, controls: Controls, onClick: () -> Unit) =
    OverPages(Modifier.keepsThere(controls)) { Button(label, onClick, kind = ButtonKind.Link) }

/** Says at the edge of the lower bar that the server has not taken where the member reads. */
@Composable
private fun PlaceNotSaved(problem: String, modifier: Modifier) {
    val colors = BaanderTheme.colors
    val shape = RoundedCornerShape(topEnd = Radius.Md)
    Text(
        problem,
        TextRole.Caption,
        modifier
            .semantics { liveRegion = LiveRegionMode.Polite }
            .background(colors.card, shape)
            .border(1.dp, colors.border, shape)
            .windowInsetsPadding(edges.only(WindowInsetsSides.Start))
            .padding(start = 16.dp, top = 4.dp, end = 12.dp, bottom = 4.dp),
    )
}

/** Inside the edge of the window, which the pages fill. */
@Composable
private fun PagesRing() {
    val colors = BaanderTheme.colors
    Box(Modifier.fillMaxSize().drawBehind { drawRing(Rect(Offset.Zero, size), colors.ring, colors.background, outside = -4.dp) })
}

/** The surface of a button that lies over the pages. */
@Composable
internal fun OverPages(modifier: Modifier, content: @Composable BoxScope.() -> Unit) {
    val shape = RoundedCornerShape(Radius.Md)
    Box(modifier.background(BaanderTheme.colors.card, shape).border(1.dp, BaanderTheme.colors.border, shape), content = content)
}

/**
 * Turns to the page at its side of the window, which is the next one or the one before. A finger does that on the page, so the
 * button shows only when it is [asked for][isAsked] or has the focus.
 */
@Composable
private fun BoxScope.TurnButton(turn: Reader.Turn, onTurn: (Int) -> Unit, controls: Controls, isLeft: Boolean, isAsked: Boolean) = QuietButton(
    if (isLeft) Lucide.ChevronLeft else Lucide.ChevronRight,
    turn.label,
    { onTurn(turn.step) },
    isAsked,
    Modifier
        .align(if (isLeft) Alignment.CenterStart else Alignment.CenterEnd)
        .windowInsetsPadding(edges.only(WindowInsetsSides.Horizontal))
        .padding(horizontal = 8.dp)
        .readAsPart(if (isLeft) Part.LeftTurn else Part.RightTurn),
    enabled = turn.possible,
    whenShown = Modifier.keepsThere(controls),
)

/** The way back after a jump in the lower bar, in line with what else begins there. Of its name the [end] is never cut. */
@Composable
internal fun WayBack(label: String, onReturn: () -> Unit, modifier: Modifier = Modifier, end: String = "") =
    BarButton(label, onReturn, modifier.offset(x = (-12).dp), end)

/** The surface of the lower bar, as high as its [content], or as [LowBarHeight] in a low [room]. */
@Composable
internal fun LowerBar(room: ReaderRoom, modifier: Modifier, content: @Composable () -> Unit) {
    val colors = BaanderTheme.colors
    val place = modifier
        .fillMaxWidth()
        .background(colors.card)
        .drawBehind { drawRect(colors.border, size = Size(size.width, 1.dp.toPx())) }
        .windowInsetsPadding(edges.only(WindowInsetsSides.Bottom + WindowInsetsSides.Horizontal))
        .padding(horizontal = 16.dp)
    if (room.isLow) {
        InLowBar(isAtTop = false) { Box(place.heightIn(min = LowBarHeight), Alignment.Center) { content() } }
    } else {
        Box(place.padding(top = 1.dp), Alignment.Center) { content() }
    }
}

/** Why something called [name] has no pages, and another try where that makes sense, which [again] names. */
@Composable
internal fun NoPages(name: String, message: String, again: String?, isBusy: Boolean, onRetry: () -> Unit, onBack: () -> Unit) {
    Column(Modifier.fillMaxSize().windowInsetsPadding(WindowInsets.safeDrawing)) {
        BackBar(null, onBack)
        Box(Modifier.weight(1f).fillMaxWidth(), Alignment.Center) {
            Column(
                Modifier.verticalScroll(rememberScrollState()).widthIn(max = 480.dp).padding(BaanderTheme.pageMargin),
                Arrangement.spacedBy(16.dp),
                Alignment.CenterHorizontally,
            ) {
                if (name.isNotEmpty()) Text(name, TextRole.Title, align = TextAlign.Center, heading = true)
                Text(message, TextRole.Body, color = BaanderTheme.colors.destructive, align = TextAlign.Center)
                if (again != null) Button(again, onRetry, enabled = !isBusy)
            }
        }
    }
}
