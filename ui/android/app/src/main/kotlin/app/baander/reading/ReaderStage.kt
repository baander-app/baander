package app.baander.reading

import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.FiniteAnimationSpec
import androidx.compose.animation.core.animateFloatAsState
import androidx.compose.animation.core.animateRectAsState
import androidx.compose.animation.core.snap
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.widthIn
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.drawWithContent
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.inset
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.input.pointer.AwaitPointerEventScope
import androidx.compose.ui.input.pointer.PointerEventType
import androidx.compose.ui.input.pointer.PointerId
import androidx.compose.ui.input.pointer.PointerInputChange
import androidx.compose.ui.input.pointer.PointerType
import androidx.compose.ui.input.pointer.changedToDownIgnoreConsumed
import androidx.compose.ui.input.pointer.changedToUpIgnoreConsumed
import androidx.compose.ui.input.pointer.isCtrlPressed
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChange
import androidx.compose.ui.input.pointer.positionChanged
import androidx.compose.ui.input.pointer.util.VelocityTracker
import androidx.compose.ui.input.pointer.util.addPointerInputChange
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
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.Velocity
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.Palette
import app.baander.design.Ribbon
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.below
import app.baander.design.drawRibbon
import app.baander.design.inLanguage
import kotlin.math.roundToInt

/**
 * The pages of the open issue where the client core places them, with those beside them for a finger to pull in. It hands
 * on what the fingers do, and says when one [begins][onTouch]. The bar over the upper edge has [covered] so much, and the handles
 * of selected words stand in what is [free] of the window.
 */
@Composable
internal fun ReaderStage(
    model: ReaderModel,
    strip: StripScroll,
    covered: () -> Dp,
    free: Density.(IntSize) -> Rect,
    modifier: Modifier,
    onTouch: () -> Unit,
    onOpen: (key: String) -> Unit,
) {
    val reader = model.reader
    val touched by rememberUpdatedState(onTouch)
    val currentFree by rememberUpdatedState(free)
    val colors = BaanderTheme.colors
    Box(
        modifier
            .pointerInput(model, strip) {
                awaitPointerEventScope { followFingers(model, strip, handles = { handlesIn(model.reader, strip.at, currentFree(size)) }, { touched() }) }
            }
            .drawWithContent {
                drawContent()
                if (reader.scroll != null) drawRibbons(reader, strip, covered(), colors)
                for (handle in handlesIn(reader, strip.at, currentFree(IntSize(size.width.roundToInt(), size.height.roundToInt())))) {
                    drawHandle(handle, colors.primary, colors.background)
                }
            }
            // A screen reader says the pages after each turn.
            .semantics {
                liveRegion = LiveRegionMode.Polite
                contentDescription = reader.shownText
            },
    ) {
        if (reader.scroll != null) return@Box StripOfPages(model, reader.scroll, strip, onOpen)
        for (sheet in reader.sheets) key(sheet.key) { SheetOfPages(model, sheet, reader.settles, covered, onOpen) }
    }
}

/** Says a sentence that nobody sees. Nothing is said of a place that lies under something else. */
@Composable
internal fun Spoken(told: Reader.Told, modifier: Modifier) = Box(
    modifier.size(1.dp).semantics {
        liveRegion = LiveRegionMode.Polite
        text = AnnotatedString(told.text.asNews(told.count))
    },
)

/** The same sentence twice in a row counts as another for a screen reader only with something that is not heard. [count] grows each time. */
internal fun String.asNews(count: Int) = if (isEmpty() || count % 2 == 0) this else this + "\u200B"

/** Where a shown page is now, or null for one that is out of sight. Pages that scroll stand in a strip, which has [moved] so far. */
internal fun Density.placeOf(page: Int, reader: Reader, moved: Offset): Rect? {
    val sheet = reader.sheets.firstOrNull { it.side == 0 && it.pages.any { shown -> shown.page == page } } ?: return null
    val shown = sheet.pages.first { it.page == page }
    val place = sheet.placeOf(shown, Rect(Offset(sheet.left, sheet.top) * density, Size(sheet.width, sheet.height) * density))
    val by = if (reader.scroll != null) -moved else Offset(sheet.offset * density, 0f)
    return Rect(place.left.toFloat(), place.top.toFloat(), place.right.toFloat(), place.bottom.toFloat()).translate(by)
}

internal fun Density.handlesIn(reader: Reader, moved: Offset, free: Rect): List<Handle> {
    val selection = reader.selection ?: return emptyList()
    return handlesOf(selection, placeOf(selection.page, reader, moved) ?: return emptyList(), free)
}

/** Those of the pages in sight that scroll, in the part of each page that the window shows. */
private fun DrawScope.drawRibbons(reader: Reader, strip: StripScroll, covered: Dp, colors: Palette) {
    for (sheet in reader.sheets) for (page in sheet.pages) {
        if (!page.bookmarked || sheet.side != 0) continue
        val place = placeOf(page.page, reader, strip.at) ?: continue
        val at = ribbonOf(IntRect(place.left.roundToInt(), place.top.roundToInt(), place.right.roundToInt(), place.bottom.roundToInt()), size.width, page.ribbonAtLeft, covered) ?: continue
        if (at.y + Ribbon.Size.height.toPx() < place.bottom) drawRibbon(at, colors.primary, colors.background, colors.primaryForeground.takeIf { page.noted != null })
    }
}

/** So far goes a notch of a mouse wheel, in the points that the core counts. */
private const val NOTCH = 100f

/**
 * Tells the core of each finger and of the wheel, and the core decides what they mean. A finger that takes one of the
 * [handles] moves that, and nothing else. One that moves pages that scroll is [the app's][Dragging] from then on.
 */
private suspend fun AwaitPointerEventScope.followFingers(model: ReaderModel, strip: StripScroll, handles: () -> List<Handle>, onTouch: () -> Unit) {
    val fingers = mutableSetOf<PointerId>()
    val dragging = Dragging(strip)
    var held: Pair<PointerId, HandleEnd>? = null
    fun tell(phase: String, change: PointerInputChange) = model.touch(
        phase, change.id.value, change.position.x.toDp().value, change.position.y.toDp().value, change.uptimeMillis, change.type == PointerType.Mouse,
    )
    fun move(handle: HandleEnd, phase: String, change: PointerInputChange) =
        model.select(handle.key, phase, change.position.x.toDp().value, change.position.y.toDp().value)

    while (true) {
        val event = awaitPointerEvent()
        if (event.type == PointerEventType.Scroll || event.type == PointerEventType.PanMove) {
            for (change in event.changes) {
                val (x, y) = change.position
                // Two fingers on a touchpad report how far they went in pixels, and a wheel its notches.
                val by = if (event.type == PointerEventType.Scroll) change.scrollDelta * NOTCH else change.panOffset / density
                model.wheel(x.toDp().value, y.toDp().value, by, event.keyboardModifiers.isCtrlPressed, change.uptimeMillis)
                change.consume()
            }
            continue
        }
        for (change in event.changes) {
            val holding = held?.takeIf { it.first == change.id }?.second
            if (holding != null) {
                if (change.changedToUpIgnoreConsumed()) {
                    held = null
                    move(holding, if (change.isConsumed) "cancel" else "up", change)
                } else if (change.positionChanged()) {
                    move(holding, "move", change)
                }
                change.consume()
            } else if (change.changedToDownIgnoreConsumed()) {
                // The button on a page that has failed takes its press.
                if (change.isConsumed) continue
                onTouch()
                val handle = if (held == null && fingers.isEmpty()) handleUnder(change.position, handles())?.end else null
                if (handle != null) {
                    held = change.id to handle
                    move(handle, "down", change)
                    continue
                }
                fingers += change.id
                val scrolls = model.reader.scroll != null && change.type != PointerType.Mouse
                if (scrolls && fingers.size == 1) {
                    // A finger that holds a throw means nothing else by that.
                    if (strip.stop()) dragging.begin(change) else dragging.waitFor(change).also { tell("down", change) }
                    continue
                }
                // Two of them enlarge, also when the first one has moved the pages before.
                dragging.end()?.let { first -> event.changes.firstOrNull { it.id == first }?.let { tell("down", it) } }
                tell("down", change)
            } else if (change.id !in fingers) {
                continue
            } else if (change.changedToUpIgnoreConsumed()) {
                fingers -= change.id
                // Android has taken the finger for a gesture of its own, such as Back.
                if (dragging.isOf(change.id)) dragging.letGo(change, viewConfiguration.maximumFlingVelocity)
                else tell(if (change.isConsumed) "cancel" else "up", change)
            } else if (change.positionChanged()) {
                if (dragging.isOf(change.id)) dragging.move(change)
                else if (dragging.begins(change, viewConfiguration.touchSlop, isFree = model.reader.selection?.moving != true)) tell("cancel", change)
                else tell("move", change)
            }
        }
    }
}

/** The finger that moves pages that scroll, from the moment on that it has gone further than a finger that rests. */
private class Dragging(private val strip: StripScroll) {
    private var waiting: PointerInputChange? = null
    private var finger: PointerId? = null
    private var speed = VelocityTracker()

    fun isOf(id: PointerId) = finger == id

    /** The finger came down here, and can still mean something else. */
    fun waitFor(down: PointerInputChange) {
        waiting = down
        finger = null
        speed = VelocityTracker().also { it.addPointerInputChange(down) }
    }

    fun begin(down: PointerInputChange) {
        waitFor(down)
        waiting = null
        finger = down.id
    }

    /** Whether the finger moves the pages with this [change]. While they are not [free][isFree], it selects words. */
    fun begins(change: PointerInputChange, slop: Float, isFree: Boolean): Boolean {
        val down = waiting?.takeIf { it.id == change.id } ?: return false
        speed.addPointerInputChange(change)
        if (!isFree) waiting = null
        val by = change.position - down.position
        if (!isFree || !strip.isDrag(by, slop)) return false
        waiting = null
        finger = change.id
        strip.drag(change.positionChange())
        return true
    }

    fun move(change: PointerInputChange) {
        speed.addPointerInputChange(change)
        strip.drag(change.positionChange())
    }

    fun letGo(change: PointerInputChange, most: Float) {
        finger = null
        speed.addPointerInputChange(change)
        if (!change.isConsumed) strip.fling(speed.calculateVelocity(Velocity(most, most)))
    }

    /** Another finger has come. The one that has moved the pages is no longer theirs. */
    fun end(): PointerId? {
        waiting = null
        return finger.also { finger = null }
    }
}

private fun <T> settling(settles: Boolean): FiniteAnimationSpec<T> = if (settles) tween(120, easing = EaseOut) else snap()

/** The pages of a sheet at whole pixels of the window, so that their letters are clear and no gap stands between two of them. */
private fun Reader.Sheet.placeOf(page: Reader.Page, sheet: Rect): IntRect {
    val left = sheet.left + sheet.width * page.left / width
    val right = sheet.left + sheet.width * (page.left + page.width) / width
    return IntRect(left.roundToInt(), sheet.top.roundToInt(), right.roundToInt(), sheet.bottom.roundToInt())
}

/**
 * Where the ribbon of a bookmarked [page] hangs in a window of this [width]: in the outer corner of what can be seen of the
 * page below the [covered] edge. Null when that is too narrow. That corner is the left or the right one, which [atLeft] says.
 */
internal fun Density.ribbonOf(page: IntRect, width: Float, atLeft: Boolean, covered: Dp): Offset? {
    val ribbon = Ribbon.Size.width.toPx()
    val inset = Ribbon.Inset.toPx()
    val left = maxOf(page.left.toFloat(), 0f)
    val right = minOf(page.right.toFloat(), width)
    if (right - left < ribbon + 2 * inset) return null
    return Offset(if (atLeft) left + inset else right - inset - ribbon, maxOf(page.top.toFloat(), covered.toPx()))
}

@Composable
private fun SheetOfPages(model: ReaderModel, sheet: Reader.Sheet, settles: Boolean, covered: () -> Dp, onOpen: (key: String) -> Unit) {
    val pixels = LocalDensity.current.density
    val target = Rect(Offset(sheet.left, sheet.top) * pixels, Size(sheet.width, sheet.height) * pixels)
    val targetOffset = sheet.offset * pixels
    val moving by animateRectAsState(target, settling(settles))
    val movingOffset by animateFloatAsState(targetOffset, settling(settles))
    // An animation is one picture late, also one that jumps. What follows a finger must not be.
    val place = { if (settles) moving else target }
    val colors = BaanderTheme.colors
    val isShown = sheet.side == 0
    Layout(
        content = {
            // A screen reader would begin with the page at the left.
            for ((index, page) in sheet.pages.withIndex()) {
                key(page.page) { PageOfSheet(model, page, isShown, sheet.placeOf(page, target).size, Modifier.readAsPart(index), onOpen) }
            }
            PageProblem(sheet, model::retryShown)
        },
        modifier = Modifier
            .fillMaxSize()
            // A page that is larger than the window ends at its edge, and not on the page beside it.
            .graphicsLayer {
                translationX = (if (settles) movingOffset else targetOffset).roundToInt().toFloat()
                clip = true
            }
            .drawBehind {
                val sides = place()
                val corner = Offset(sides.left.roundToInt() - 0.5f, sides.top.roundToInt() - 0.5f)
                val end = Offset(sides.right.roundToInt() + 0.5f, sides.bottom.roundToInt() + 0.5f)
                drawRect(colors.border, corner, Rect(corner, end).size, style = Stroke(1f))
            }
            .drawWithContent {
                drawContent()
                for (page in sheet.pages) {
                    if (!page.bookmarked) continue
                    ribbonOf(sheet.placeOf(page, place()), size.width, page.ribbonAtLeft, covered())?.let {
                        drawRibbon(it, colors.primary, colors.background, colors.primaryForeground.takeIf { page.noted != null })
                    }
                }
            }
            .below(!isShown)
            .then(if (isShown) Modifier else Modifier.clearAndSetSemantics {}),
    ) { parts, window ->
        // What is said about the whole sheet comes after its pages.
        val places = sheet.pages.map { sheet.placeOf(it, place()) }.let { it + it.reduce(IntRect::union) }
        val drawn = parts.zip(places) { part, at -> part.measure(roomFor(IntSize(at.width.coerceAtLeast(0), at.height.coerceAtLeast(0)))) }
        layout(window.maxWidth, window.maxHeight) { for ((part, at) in drawn.zip(places)) part.place(at.topLeft) }
    }
}

private fun IntRect.union(other: IntRect) = IntRect(minOf(left, other.left), minOf(top, other.top), maxOf(right, other.right), maxOf(bottom, other.bottom))

/** Constraints have too few bits for the height of a long strip that is enlarged on a wide screen. Its room then ends above its end. */
internal fun roomFor(page: IntSize) = Constraints.fitPrioritizingWidth(page.width, page.width, page.height, page.height)

/** How much of a [page] lies below its room. */
private fun DrawScope.belowRoom(page: IntSize): Float =
    if (roomFor(page).maxHeight == page.height) 0f else size.width * page.height / page.width - size.height

/** One page: its picture, and until that can be drawn its small one enlarged, or a sentence about the wait. */
@Composable
internal fun PageOfSheet(model: ReaderModel, page: Reader.Page, isShown: Boolean, size: IntSize, modifier: Modifier, onOpen: (key: String) -> Unit) {
    val colors = BaanderTheme.colors
    val drawn = if (page.sharpPicture > 0 && (size.width > page.picture)) page.sharpPicture else page.picture
    val usual = pictureOf(model, page.page, drawn, size)
    // It stays after the core has told of the usual one, which is decoded first.
    val small = pictureOf(model, page.page, page.smallPicture, size)
    val picture = usual ?: small
    val paper = Paper.of(model.reader.paper)
    Box(
        modifier.background(colors.muted).drawBehind {
            inset(0f, 0f, 0f, -belowRoom(size)) {
                drawPage(picture, paper)
                drawMarks(page, paper.marks)
            }
        },
        Alignment.Center,
    ) {
        if (page.text.isNotEmpty()) Box(Modifier.fillMaxSize().semantics { text = inLanguage(page.text, model.reader.language) })
        if (isShown && page.highlights.isNotEmpty()) OpenableHighlights(page.highlights, onOpen)
        if (page.waitingText.isNotEmpty()) {
            val aloud = Modifier.padding(16.dp).semantics { liveRegion = LiveRegionMode.Polite }
            Text(page.waitingText, TextRole.Body, aloud, colors.mutedForeground, align = TextAlign.Center)
        }
        PageProblem(page) { model.retryPage(page.page) }
    }
}

/** Why the pages of this [place] are missing, over all of it, with a button that asks for them again where that makes sense. */
@Composable
private fun PageProblem(place: Reader.Place, onRetry: () -> Unit) {
    if (place.problemText.isEmpty()) return
    val colors = BaanderTheme.colors
    Box(Modifier.fillMaxSize().background(colors.card), Alignment.Center) {
        Column(Modifier.widthIn(max = 320.dp).padding(16.dp), Arrangement.spacedBy(16.dp), Alignment.CenterHorizontally) {
            Text(place.problemText, TextRole.Body, Modifier.semantics { liveRegion = LiveRegionMode.Polite }, colors.destructive, align = TextAlign.Center)
            if (place.mayRetry) Button(stringResource(R.string.reader_retry), onRetry, Modifier.semantics { contentDescription = place.retryLabel })
        }
    }
}

/** The [picture] of a page over the whole place, as it looks on this [paper]. */
internal fun DrawScope.drawPage(picture: PagePicture?, paper: Paper) {
    picture?.drawOn(this, paper)
}

/** While a page is zoomed step by step its picture is made once, a little after the last step. */
private const val REST = 160L

/**
 * The picture of a page that the server has [drawn] so wide, or 0, for a place of this [size]. Letters are clear only when a
 * pixel of it is one of the screen, so each size has its own.
 */
@Composable
internal fun pictureOf(model: ReaderModel, page: Int, drawn: Int, size: IntSize): PagePicture? {
    var picture by remember { mutableStateOf<PagePicture?>(null) }
    LaunchedEffect(model, drawn, size) {
        if (drawn == 0 || size.width <= 0 || size.height <= 0) return@LaunchedEffect
        picture = model.picture(page, drawn, size, rest = if (picture == null) 0 else REST) ?: picture
    }
    return picture
}
