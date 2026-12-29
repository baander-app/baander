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
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.FilterQuality
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.input.pointer.AwaitPointerEventScope
import androidx.compose.ui.input.pointer.PointerId
import androidx.compose.ui.input.pointer.PointerInputChange
import androidx.compose.ui.input.pointer.changedToDownIgnoreConsumed
import androidx.compose.ui.input.pointer.changedToUpIgnoreConsumed
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChanged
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
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.below
import kotlin.math.roundToInt
import kotlinx.coroutines.delay

/**
 * The pages of the open issue where the client core places them, with those beside them for a finger to pull in. It hands
 * on what the fingers do, and says when one [begins][onTouch].
 */
@Composable
internal fun ReaderStage(model: ReaderModel, modifier: Modifier, onTouch: () -> Unit) {
    val reader = model.reader
    val touched by rememberUpdatedState(onTouch)
    Box(
        modifier
            .pointerInput(model) { awaitPointerEventScope { followFingers(model) { touched() } } }
            // A screen reader says the pages after each turn.
            .semantics {
                liveRegion = LiveRegionMode.Polite
                contentDescription = reader.shownText
            },
    ) {
        for (sheet in reader.sheets) key(sheet.key) { SheetOfPages(model, sheet, reader.settles) }
    }
}

/** How near to the left or right edge a tap turns the page: where the buttons for that are, and further in on a wide window. */
private val EdgeWidth = 64.dp
private const val EDGE_SHARE = 0.125f

/**
 * Tells the core of each finger. A tap at an edge is no business of its own there: it turns without the wait for a second
 * tap, or moves a page that is larger than the window as an arrow key does.
 */
private suspend fun AwaitPointerEventScope.followFingers(model: ReaderModel, onTouch: () -> Unit) {
    val fingers = mutableSetOf<PointerId>()
    var tap: PointerInputChange? = null
    fun tell(phase: String, change: PointerInputChange) =
        model.touch(phase, change.id.value, change.position.x.toDp().value, change.position.y.toDp().value, change.uptimeMillis)

    while (true) {
        val event = awaitPointerEvent()
        for (change in event.changes) {
            if (change.changedToDownIgnoreConsumed()) {
                // The button on a page that has failed takes its press.
                if (change.isConsumed) continue
                onTouch()
                fingers += change.id
                tap = change.takeIf { event.changes.size == 1 }
                tell("down", change)
            } else if (change.id !in fingers) {
                continue
            } else if (change.changedToUpIgnoreConsumed()) {
                fingers -= change.id
                val key = tap?.let { keyOfTap(model.reader, it, change) }
                // Android has taken the finger for a gesture of its own, such as Back.
                tell(if (change.isConsumed || key != null) "cancel" else "up", change)
                if (key != null) model.press(key)
            } else if (change.positionChanged()) {
                tell("move", change)
            }
        }
    }
}

/** What a tap from [down] to [up] at an edge means, if it is one and something is on that side. */
private fun AwaitPointerEventScope.keyOfTap(reader: Reader, down: PointerInputChange, up: PointerInputChange): String? {
    val isTap = !up.isConsumed && up.id == down.id && (up.position - down.position).getDistance() < viewConfiguration.touchSlop &&
        up.uptimeMillis - down.uptimeMillis < viewConfiguration.longPressTimeoutMillis
    val edge = maxOf(EdgeWidth.toPx(), size.width * EDGE_SHARE)
    return when {
        !isTap -> null
        up.position.x < edge -> "left".takeIf { reader.before || reader.movable }
        up.position.x > size.width - edge -> "right".takeIf { reader.after || reader.movable }
        else -> null
    }
}

private fun <T> settling(settles: Boolean): FiniteAnimationSpec<T> = if (settles) tween(120, easing = EaseOut) else snap()

/** The pages of a sheet at whole pixels of the window, so that their letters are clear and no gap stands between two of them. */
private fun Reader.Sheet.placeOf(page: Reader.Page, sheet: Rect): IntRect {
    val left = sheet.left + sheet.width * page.left / width
    val right = sheet.left + sheet.width * (page.left + page.width) / width
    return IntRect(left.roundToInt(), sheet.top.roundToInt(), right.roundToInt(), sheet.bottom.roundToInt())
}

@Composable
private fun SheetOfPages(model: ReaderModel, sheet: Reader.Sheet, settles: Boolean) {
    val pixels = LocalDensity.current.density
    val target = Rect(Offset(sheet.left, sheet.top) * pixels, Size(sheet.width, sheet.height) * pixels)
    val targetOffset = sheet.offset * pixels
    val moving by animateRectAsState(target, settling(settles))
    val movingOffset by animateFloatAsState(targetOffset, settling(settles))
    // An animation is one picture late, also one that jumps. What follows a finger must not be.
    val place = { if (settles) moving else target }
    val border = BaanderTheme.colors.border
    val isShown = sheet.side == 0
    Layout(
        content = {
            for (page in sheet.pages) {
                key(page.page) { PageOfSheet(model, page, isShown, sheet.placeOf(page, target).size) }
            }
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
                drawRect(border, corner, Rect(corner, end).size, style = Stroke(1f))
            }
            .below(!isShown)
            .then(if (isShown) Modifier else Modifier.clearAndSetSemantics {}),
    ) { pages, window ->
        val places = sheet.pages.map { sheet.placeOf(it, place()) }
        val drawn = pages.zip(places) { page, at -> page.measure(Constraints.fixed(at.width.coerceAtLeast(0), at.height.coerceAtLeast(0))) }
        layout(window.maxWidth, window.maxHeight) { for ((page, at) in drawn.zip(places)) page.place(at.topLeft) }
    }
}

/** One page: its picture, or why there is none. */
@Composable
private fun PageOfSheet(model: ReaderModel, page: Reader.Page, isShown: Boolean, size: IntSize) {
    val colors = BaanderTheme.colors
    val picture = pictureOf(model, page, size)
    Box(
        Modifier.background(if (page.problemText.isEmpty()) colors.muted else colors.card).drawBehind {
            if (picture != null) drawImage(picture, dstSize = IntSize(this.size.width.roundToInt(), this.size.height.roundToInt()), filterQuality = FilterQuality.Low)
        },
        Alignment.Center,
    ) {
        if (page.text.isNotEmpty()) Box(Modifier.fillMaxSize().semantics { text = AnnotatedString(page.text) })
        if (page.problemText.isNotEmpty() && picture == null) {
            Column(Modifier.widthIn(max = 320.dp).padding(16.dp), Arrangement.spacedBy(16.dp), Alignment.CenterHorizontally) {
                Text(page.problemText, TextRole.Body, color = colors.destructive, align = TextAlign.Center)
                if (page.mayRetry) {
                    val name = stringResource(R.string.reader_retry_page, page.page)
                    Button(stringResource(R.string.try_again), { model.retryPage(page.page) }, Modifier.semantics { contentDescription = name })
                }
            }
        }
    }
}

/** While a page is zoomed step by step its picture is made once, a little after the last step. */
private const val REST = 160L

/** The picture of a page for a place of this [size]. Letters are clear only when a pixel of it is one of the screen, so each size has its own. */
@Composable
private fun pictureOf(model: ReaderModel, page: Reader.Page, size: IntSize): ImageBitmap? {
    var picture by remember { mutableStateOf<ImageBitmap?>(null) }
    val drawn = if (page.sharpPicture > 0 && (size.width > page.picture)) page.sharpPicture else page.picture
    LaunchedEffect(model, drawn, size) {
        if (drawn == 0 || size.width <= 0 || size.height <= 0) return@LaunchedEffect
        if (picture != null) delay(REST)
        picture = model.picture(page.page, drawn, size) ?: picture
    }
    return picture
}
