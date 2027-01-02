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
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.pointer.AwaitPointerEventScope
import androidx.compose.ui.input.pointer.PointerId
import androidx.compose.ui.input.pointer.PointerType
import androidx.compose.ui.input.pointer.changedToDownIgnoreConsumed
import androidx.compose.ui.input.pointer.changedToUpIgnoreConsumed
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChanged
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import app.baander.design.Button
import app.baander.design.ReadingText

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
                .padding(start = 24.dp, top = 24.dp, end = 24.dp, bottom = 32.dp),
            horizontalAlignment = Alignment.CenterHorizontally,
        ) {
            val size = text.size.dp
            // A line has as many letters as in a book.
            Column(Modifier.widthIn(max = (text.size * 38).dp).fillMaxWidth(), Arrangement.spacedBy(text.size.dp)) {
                for (page in text.pages) PageWords(page, size, ink)
                if (text.message.isNotEmpty()) ReadingText(text.message, size, ink, Modifier.semantics { liveRegion = LiveRegionMode.Polite })
                Turns(model)
            }
        }
    }
}

private val None = PaddingValues()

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

@Composable
private fun PageWords(page: Reader.PageText, size: Dp, ink: Color) {
    ReadingText(page.title, size * 0.85f, ink.copy(alpha = 0.7f), heading = true)
    for (paragraph in page.paragraphs) ReadingText(paragraph, size, ink)
    if (page.message.isNotEmpty()) ReadingText(page.message, size, ink, Modifier.semantics { liveRegion = LiveRegionMode.Polite })
}

/** Whoever has read to the end turns there. */
@Composable
private fun Turns(model: ReaderModel) = Row(Modifier.fillMaxWidth().padding(top = 16.dp), Arrangement.SpaceBetween) {
    for (turn in listOf(model.reader.leftTurn, model.reader.rightTurn)) Button(turn.label, { model.turn(turn.step) }, enabled = turn.possible)
}
