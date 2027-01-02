package app.baander.reading

import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.animateScrollBy
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.pointer.AwaitPointerEventScope
import androidx.compose.ui.input.pointer.PointerId
import androidx.compose.ui.input.pointer.PointerType
import androidx.compose.ui.input.pointer.changedToDownIgnoreConsumed
import androidx.compose.ui.input.pointer.changedToUpIgnoreConsumed
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChanged
import androidx.compose.ui.layout.LayoutCoordinates
import androidx.compose.ui.layout.onPlaced
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.TextLayoutResult
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import app.baander.design.Button
import app.baander.design.ReaderMarks
import app.baander.design.ReadingText
import kotlin.math.roundToInt
import kotlinx.coroutines.flow.filterNotNull
import kotlinx.coroutines.flow.first

/**
 * The words of the shown pages as paragraphs in the place of the pages, on their paper, for small print on a small screen. The
 * bars take so much [above] and [below] it. A finger that does not scroll is the core's, as on the pages.
 */
@Composable
internal fun PagesAsText(model: ReaderModel, text: Reader.PagesText, above: Dp, below: Dp, hasBars: Boolean, modifier: Modifier, onTouch: () -> Unit) {
    val reader = model.reader
    val paper = Paper.of(reader.paper)
    val ink = if (paper == Paper.Inverted) Color.White else Color.Black
    val touched by rememberUpdatedState(onTouch)
    val bars = PaddingValues(top = above, bottom = below)
    // Each page begins at its top.
    key(text.pages.firstOrNull()?.page) {
        val scroll = rememberScrollState()
        LaunchedEffect(model) {
            model.textKeys.collect { name ->
                val by = model.pressInText(name, atStart = !scroll.canScrollBackward, atEnd = !scroll.canScrollForward)
                if (by != 0f) scroll.animateScrollBy(by * scroll.viewportSize, tween(120, easing = EaseOut))
            }
        }
        // The find that somebody has stepped to, in the text from its first line on.
        var find by remember { mutableStateOf<Float?>(null) }
        val room by rememberUpdatedState(if (hasBars) 0.dp else above + below)
        val density = LocalDensity.current
        LaunchedEffect(text.pages.firstOrNull { it.findsChosen }?.page) {
            if (text.pages.none { it.findsChosen }) return@LaunchedEffect
            val place = snapshotFlow { find }.filterNotNull().first()
            // To the middle between the bars, which come with such a step.
            with(density) { scroll.scrollTo((place + TopEdge.toPx() - (scroll.viewportSize - room.toPx()) / 2).roundToInt()) }
        }
        Column(
            modifier
                .background(paper.swatch)
                .pointerInput(model) { awaitPointerEventScope { followFingersOnText(model) { touched() } } }
                .semantics {
                    liveRegion = LiveRegionMode.Polite
                    contentDescription = reader.shownText
                }
                // What the focus goes to would stand under the bars while they are there. Nothing moves when they come or go:
                // the room is the same, and so is the distance that the text has moved.
                .padding(if (hasBars) bars else None)
                .verticalScroll(scroll)
                .padding(if (hasBars) None else bars)
                .windowInsetsPadding(edges.only(WindowInsetsSides.Horizontal))
                .padding(start = 24.dp, top = TopEdge, end = 24.dp, bottom = 32.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            val size = text.size.dp
            // A line has as many letters as in a book.
            var whole by remember { mutableStateOf<LayoutCoordinates?>(null) }
            Column(Modifier.widthIn(max = (text.size * 38).dp).fillMaxWidth().onPlaced { whole = it }, Arrangement.spacedBy(text.size.dp)) {
                for (page in text.pages) PageWords(page, reader.language, size, ink, paper.marks) { place, at -> find = whole?.localPositionOf(place, at)?.y }
                if (text.message.isNotEmpty()) ReadingText(text.message, size, ink, Modifier.semantics { liveRegion = LiveRegionMode.Polite })
                Turns(model)
            }
        }
    }
}

private val None = PaddingValues()
private val TopEdge = 24.dp

/** Tells the core of each finger until the text takes that to scroll. One on a button is no business of the core. */
private suspend fun AwaitPointerEventScope.followFingersOnText(model: ReaderModel, onTouch: () -> Unit) {
    val fingers = mutableSetOf<PointerId>()
    while (true) {
        for (change in awaitPointerEvent().changes) {
            val phase = when {
                change.changedToDownIgnoreConsumed() && !change.isConsumed -> "down".also { fingers += change.id; onTouch() }
                change.id !in fingers -> continue
                change.isConsumed -> "cancel".also { fingers -= change.id }
                change.changedToUpIgnoreConsumed() -> "up".also { fingers -= change.id }
                change.positionChanged() -> "move"
                else -> continue
            }
            model.touch(phase, change.id.value, change.position.x.toDp().value, change.position.y.toDp().value, change.uptimeMillis, change.type == PointerType.Mouse)
        }
    }
}

/** The words of a page in their [language]. [onFind] hears where the first find of the page stands that somebody has stepped to. */
@Composable
private fun PageWords(
    page: Reader.PageText, language: String, size: Dp, ink: Color, marks: ReaderMarks, onFind: (paragraph: LayoutCoordinates, at: Offset) -> Unit,
) {
    ReadingText(page.title, size * 0.85f, ink.copy(alpha = 0.7f), heading = true)
    val chosen = if (page.findsChosen) page.paragraphs.firstOrNull { paragraph -> paragraph.pieces.any { it.match } } else null
    for (paragraph in page.paragraphs) Words(paragraph, language, size, ink, marks, page.findsChosen, onFind.takeIf { paragraph === chosen })
    if (page.message.isNotEmpty()) ReadingText(page.message, size, ink, Modifier.semantics { liveRegion = LiveRegionMode.Polite })
}

/** A paragraph, in which the finds have the outline that they have on the page. */
@Composable
private fun Words(
    paragraph: Reader.Paragraph, language: String, size: Dp, ink: Color, marks: ReaderMarks, isChosen: Boolean, onFind: ((LayoutCoordinates, Offset) -> Unit)?,
) {
    val finds = remember(paragraph) {
        var end = 0
        paragraph.pieces.map { it.match to end..<(end + it.text.length).also { next -> end = next } }.filter { (isMatch) -> isMatch }.map { it.second }
    }
    var layout by remember { mutableStateOf<TextLayoutResult?>(null) }
    ReadingText(
        remember(paragraph) { paragraph.pieces.joinToString("") { it.text } },
        size,
        ink,
        Modifier
            .drawBehind { layout?.let { for (find in finds) for (line in it.linesOf(find)) drawFind(line, marks, isChosen) } }
            .onPlaced { place -> if (onFind != null) layout?.linesOf(finds.first())?.firstOrNull()?.let { onFind(place, it.center) } },
        headline = paragraph.headline,
        language = language,
    ) { layout = it }
}

/** Where a [part] of the text stands, as one box for each line. */
private fun TextLayoutResult.linesOf(part: IntRange): List<Rect> =
    part.filter { it < layoutInput.text.length }.groupBy { getLineForOffset(it) }.values.map { letters ->
        letters.map(::getBoundingBox).filter { it.width > 0 }.ifEmpty { listOf(getBoundingBox(letters.first())) }
            .reduce { all, one -> Rect(minOf(all.left, one.left), minOf(all.top, one.top), maxOf(all.right, one.right), maxOf(all.bottom, one.bottom)) }
    }

/** Whoever has read to the end turns there. */
@Composable
private fun Turns(model: ReaderModel) = Row(Modifier.fillMaxWidth().padding(top = 16.dp), Arrangement.SpaceBetween) {
    for (turn in listOf(model.reader.leftTurn, model.reader.rightTurn)) Button(turn.label, { model.turn(turn.step) }, enabled = turn.possible)
}
