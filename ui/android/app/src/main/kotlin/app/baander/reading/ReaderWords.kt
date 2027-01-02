package app.baander.reading

import android.content.ClipData
import android.os.Build
import androidx.annotation.StringRes
import androidx.compose.foundation.focusGroup
import androidx.compose.foundation.focusable
import androidx.compose.foundation.interaction.MutableInteractionSource
import androidx.compose.foundation.interaction.collectIsFocusedAsState
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.focus.FocusDirection
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusProperties
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.BlendMode
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.platform.ClipEntry
import androidx.compose.ui.platform.LocalClipboard
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.onClick
import androidx.compose.ui.semantics.role
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Item
import app.baander.core.News
import app.baander.design.BaanderTheme
import app.baander.design.ColorButton
import app.baander.design.FloatingBar
import app.baander.design.HighlightColors
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.ReaderMarks
import app.baander.design.WordButton
import app.baander.design.drawRing
import kotlin.math.abs
import kotlin.math.max
import kotlin.math.roundToInt
import kotlinx.coroutines.launch

/** The color of a highlight, as the client core names it. */
private fun ReaderMarks.of(color: String): HighlightColors = when (color) {
    "green" -> green
    "blue" -> blue
    "pink" -> pink
    else -> yellow
}

/** The color of a highlight as a list or a button shows it. */
internal fun swatchOf(color: String): HighlightColors = ReaderMarks.Light.of(color)

/** Where a box stands on a page that is [at] this place. */
internal fun Reader.Box.on(at: Rect) =
    Rect(Offset(at.left + left * at.width, at.top + top * at.height), Size(width * at.width, height * at.height))

private fun List<Reader.Box>.around(at: Rect): Rect = map { it.on(at) }.reduce { one, other ->
    Rect(minOf(one.left, other.left), minOf(one.top, other.top), maxOf(one.right, other.right), maxOf(one.bottom, other.bottom))
}

/** The boxes as one shape: those of tight lines overlap, and would be darker there if each were filled for itself. */
private fun List<Reader.Box>.shapeOn(at: Rect) = Path().also { shape -> for (box in this) shape.addRect(box.on(at)) }

private val HighlightLine = 2.dp
private val OutlineWidth = 2.dp
private val OutlineEdge = 1.dp

/** The edge of a find and of the cursor lies on the letters around the word, which show through it. */
private val ReaderMarks.thinEdge get() = edge.copy(alpha = 0.6f)

/** The finds that somebody has stepped to have a thicker outline, and so much of its color within. */
private val ChosenWidth = 3.dp
private const val CHOSEN = 0.28f

/** What lies over the picture of a page: highlights, found words, and what somebody selects now. */
internal fun DrawScope.drawMarks(page: Reader.Page, colors: ReaderMarks) {
    val whole = Rect(Offset.Zero, size)
    // Like ink it leaves the letters below it as dark as they are. On black paper it would leave nothing to see.
    val ink = if (colors == ReaderMarks.Light) BlendMode.Multiply else BlendMode.SrcOver
    for (highlight in page.highlights) {
        val color = colors.of(highlight.color)
        drawPath(highlight.boxes.shapeOn(whole), color.fill, blendMode = ink)
        val line = HighlightLine.toPx()
        for (box in highlight.boxes) box.on(whole).let { drawRect(color.line, Offset(it.left, it.bottom - line), Size(it.width, line)) }
        if (highlight.chosen) drawOutline(highlight.boxes.around(whole), color.line, colors.edge)
    }
    for (find in page.finds) for (box in find.boxes) drawFind(box.on(whole), colors, page.findsChosen)
    if (page.selected.isNotEmpty()) drawPath(page.selected.shapeOn(whole), colors.selection)
    page.cursor?.let { drawOutline(it.on(whole), colors.cursor, colors.thinEdge) }
}

/** A line around a [place], with an [edge] that shows it on every photo. */
internal fun DrawScope.drawFind(place: Rect, colors: ReaderMarks, isChosen: Boolean) {
    if (isChosen) drawRect(colors.find, place.topLeft, place.size, alpha = CHOSEN)
    drawOutline(place, colors.find, colors.thinEdge, if (isChosen) ChosenWidth else OutlineWidth)
}

private fun DrawScope.drawOutline(place: Rect, color: Color, edge: Color, width: Dp = OutlineWidth) {
    val line = width.toPx()
    val outside = place.inflate(line)
    drawRect(edge, outside.topLeft, outside.size, style = Stroke(line + 2 * OutlineEdge.toPx()))
    drawRect(color, outside.topLeft, outside.size, style = Stroke(line))
}

/** Which end of the selected words a handle moves, as the client core names it. */
internal enum class HandleEnd(val key: String) { Start("start"), End("end") }

/** A handle: a stem at the edge of a word, from [top] to [bottom], and a [knob] at one end of that for the finger. */
internal data class Handle(val end: HandleEnd, val x: Float, val top: Float, val bottom: Float, val knob: Offset)

private val KnobRadius = 10.dp
private val KnobReach = 24.dp

/**
 * The handles of the [selection] on a page that is [at] this place. Each knob is outside of the words and below their line,
 * or above it where the [free] part of the window ends, and always inside the window.
 */
internal fun Density.handlesOf(selection: Reader.Selection, at: Rect, free: Rect): List<Handle> {
    val start = selection.start
    val end = selection.end
    if (!selection.handles || start == null || end == null) return emptyList()
    return listOf(handleOf(HandleEnd.Start, start, at, free), handleOf(HandleEnd.End, end, at, free))
}

private fun Density.handleOf(which: HandleEnd, end: Reader.End, at: Rect, free: Rect): Handle {
    val radius = KnobRadius.toPx()
    val x = at.left + end.x * at.width
    val top = at.top + end.top * at.height
    val bottom = top + end.height * at.height
    val knobX = (if (which == HandleEnd.Start) x - radius else x + radius).coerceIn(free.left + radius, max(free.left + radius, free.right - radius))
    val isBelow = bottom + 2 * radius <= free.bottom
    return Handle(which, x, top, bottom, Offset(knobX, if (isBelow) bottom + radius else top - radius))
}

/** The handle that a finger at this place takes: the nearest of those that are within its reach. */
internal fun Density.handleUnder(finger: Offset, handles: List<Handle>): Handle? {
    val reach = KnobReach.toPx()
    return handles.filter { abs(it.knob.x - finger.x) <= reach && abs(it.knob.y - finger.y) <= reach }.minByOrNull { (it.knob - finger).getDistanceSquared() }
}

internal fun DrawScope.drawHandle(handle: Handle, color: Color, edge: Color) {
    val radius = KnobRadius.toPx()
    val width = 2.dp.toPx()
    val rim = OutlineEdge.toPx()
    drawRect(edge, Offset(handle.x - width / 2 - rim, handle.top), Size(width + 2 * rim, handle.bottom - handle.top))
    drawCircle(edge, radius, handle.knob)
    drawRect(color, Offset(handle.x - width / 2, handle.top), Size(width, handle.bottom - handle.top))
    drawCircle(color, radius - rim, handle.knob)
}

/** A highlight takes no less room than a finger needs, for somebody who feels their way with a screen reader. */
private val LeastPlace = 48.dp

/**
 * The highlights of a page for those who use no finger: each has a name, and Enter or a screen reader opens the bar over it.
 * They take no touches, because a finger on them can also turn or move the page.
 */
@Composable
internal fun BoxScope.OpenableHighlights(highlights: List<Reader.Highlight>, onOpen: (key: String) -> Unit) = Layout(
    content = { for (highlight in highlights) key(highlight.key) { OpenableHighlight(highlight, onOpen) } },
    Modifier.matchParentSize(),
) { children, room ->
    val whole = Rect(0f, 0f, room.maxWidth.toFloat(), room.maxHeight.toFloat())
    val places = highlights.map { highlight ->
        val around = highlight.boxes.around(whole)
        val least = LeastPlace.toPx()
        around.inflate(max(0f, (least - around.width) / 2), max(0f, (least - around.height) / 2))
    }
    val drawn = children.zip(places) { child, place -> child.measure(Constraints.fixed(place.width.roundToInt(), place.height.roundToInt())) }
    layout(room.maxWidth, room.maxHeight) { for ((child, place) in drawn.zip(places)) child.place(place.left.roundToInt(), place.top.roundToInt()) }
}

private fun Rect.inflate(sides: Float, ends: Float) = Rect(left - sides, top - ends, right + sides, bottom + ends)

@Composable
private fun OpenableHighlight(highlight: Reader.Highlight, onOpen: (key: String) -> Unit) {
    val interactions = remember { MutableInteractionSource() }
    val isFocused by interactions.collectIsFocusedAsState()
    val colors = BaanderTheme.colors
    Box(
        Modifier
            .semantics {
                role = Role.Button
                contentDescription = highlight.label
                onClick {
                    onOpen(highlight.key)
                    true
                }
            }
            .onKeyEvent { event ->
                val isPress = event.key == Key.Enter || event.key == Key.NumPadEnter || event.key == Key.DirectionCenter
                if (isPress && event.type == KeyEventType.KeyDown && event.nativeKeyEvent.repeatCount == 0) onOpen(highlight.key)
                isPress
            }
            .focusable(interactionSource = interactions)
            .drawBehind { if (isFocused) drawRing(Rect(Offset.Zero, size), colors.ring, colors.background, outside = -4.dp) },
    )
}

/** How far the bar is from the words, and from the edges of what is free of the window. */
private val BarGap = 8.dp

/** What the bar is about: something that is [around] this place and has these [handles], in the [free] part of the window. */
internal class BarPlace(val around: Rect, val handles: List<Handle>, val free: Rect)

/**
 * Where a bar of this [size] stands: above what it is about, or below that and its handles, or in the middle over it when
 * neither has room. It keeps this [distance] from that. Null when nothing of it is in sight.
 */
internal fun Density.placeBar(size: IntSize, about: BarPlace, distance: Dp = BarGap): IntOffset? {
    val around = about.around
    val free = about.free
    if (!around.overlaps(free)) return null
    val gap = distance.toPx()
    val knobs = about.handles.map { it.knob.y }
    val radius = KnobRadius.toPx()
    val top = (knobs.map { it - radius } + around.top).min()
    val bottom = (knobs.map { it + radius } + around.bottom).max()
    val above = top - gap - size.height
    val below = bottom + gap
    val y = when {
        above >= free.top + gap -> above
        below + size.height <= free.bottom - gap -> below
        else -> free.center.y - size.height / 2f
    }
    val x = (around.center.x - size.width / 2f).coerceIn(free.left + gap, max(free.left + gap, free.right - gap - size.width))
    return IntOffset(x.roundToInt(), y.roundToInt())
}

/**
 * The bar over the selected words or over a highlight that is open, with what can be done with them, where [placed] tells. The
 * [search] for them is in what is open. Where the pages have the room, all but the colors [are words][hasWords]. The [first] button
 * gets the focus when a key has asked for it.
 */
@Composable
internal fun SelectionBar(
    model: PagesModel,
    news: News,
    selection: Marked,
    search: String,
    onSearch: () -> Unit,
    hasWords: Boolean,
    first: FocusRequester,
    modifier: Modifier,
    placed: Density.(window: IntSize) -> BarPlace?,
) {
    val focus = LocalFocusManager.current
    Layout(
        content = {
            // The arrows stay inside, and mean nothing to the page.
            val inside = Modifier
                .focusProperties { onExit = { if (requestedFocusDirection in Sideways) cancelFocusChange() } }
                .focusGroup()
                .onKeyEvent { event ->
                    val direction = when (event.key) {
                        Key.DirectionLeft -> FocusDirection.Left
                        Key.DirectionRight -> FocusDirection.Right
                        Key.DirectionUp, Key.DirectionDown, Key.MoveHome, Key.MoveEnd -> null
                        else -> return@onKeyEvent false
                    }
                    if (direction != null && event.type == KeyEventType.KeyDown) focus.moveFocus(direction)
                    true
                }
            FloatingBar(inside, selection.problemText, hasWords) { BarButtons(model, news, selection, search, onSearch, hasWords, first) }
        },
        modifier.fillMaxSize(),
    ) { bars, window ->
        val gaps = 2 * BarGap.roundToPx()
        val bar = bars.single().measure(Constraints(maxWidth = (window.maxWidth - gaps).coerceAtLeast(0)))
        layout(window.maxWidth, window.maxHeight) {
            val place = placed(IntSize(window.maxWidth, window.maxHeight)) ?: return@layout
            placeBar(IntSize(bar.width, bar.height), place)?.let { bar.place(it) }
        }
    }
}

/** Puts a text of the client core into the clipboard, if there is one, and is [done][onDone]. */
@Composable
internal fun rememberCopying(news: News, text: suspend () -> Item?, onDone: () -> Unit = {}): () -> Unit {
    val clipboard = LocalClipboard.current
    val scope = rememberCoroutineScope()
    return {
        scope.launch {
            val copied = text() ?: return@launch
            clipboard.setClipEntry(ClipEntry(ClipData.newPlainText(null, copied.text("text"))))
            // Later versions of Android show themselves what was copied.
            if (Build.VERSION.SDK_INT < Build.VERSION_CODES.TIRAMISU) news.tell(copied.text("message"))
            onDone()
        }
    }
}

private val Sideways = listOf(FocusDirection.Left, FocusDirection.Right, FocusDirection.Up, FocusDirection.Down)

@Composable
private fun BarButtons(model: PagesModel, news: News, selection: Marked, search: String, onSearch: () -> Unit, hasWords: Boolean, first: FocusRequester) {
    // The word cursor of a keyboard stays.
    val copy = rememberCopying(news, model::selectedText) { model.press("escape") }
    val mayHighlight = selection.problemText.isEmpty()
    @Composable
    fun Act(icon: Lucide, @StringRes word: Int, name: String, onPress: () -> Unit, modifier: Modifier = Modifier, enabled: Boolean = true) =
        if (hasWords) WordButton(stringResource(word), name, onPress, modifier, enabled = enabled) else IconButton(icon, name, onPress, modifier, enabled = enabled)
    Act(Lucide.Copy, R.string.selection_copy, stringResource(R.string.selection_copy), copy, Modifier.focusRequester(first))
    Act(Lucide.Search, R.string.kind_search, search, onSearch)
    for ((value, label) in model.pages.highlightColors) {
        ColorButton(swatchOf(value), label, isChosen = selection.isHighlight && value == selection.color, { model.highlight(value) }, enabled = mayHighlight)
    }
    Act(Lucide.Pencil, R.string.note, selection.noteLabel, model::writeNote, enabled = mayHighlight)
    if (selection.removable) Act(Lucide.Trash2, R.string.selection_remove, stringResource(R.string.highlight_remove), model::removeHighlight)
}
