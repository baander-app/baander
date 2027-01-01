package app.baander.playing

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectVerticalDragGestures
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.produceState
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.geometry.CornerRadius
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.IconButton
import app.baander.design.InitialMark
import app.baander.design.Lucide
import app.baander.design.PlayButton
import app.baander.design.R as DesignR
import app.baander.design.Radius
import app.baander.design.SeekBar
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Well
import app.baander.design.clock
import app.baander.design.returnsHere
import app.baander.library.Cover
import app.baander.listening.SpokenCover
import app.baander.playback.service.Playback
import kotlinx.coroutines.delay
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds

/** What plays, here or on another device, in one line above the words of the kinds. A tap or a swipe upwards opens it. */
@Composable
fun PlayerStrip(playing: Playing, onOpen: () -> Unit, modifier: Modifier = Modifier) {
    val hasFailed = playing.getting?.failed == true
    // The reason is a whole sentence. Beside a button it would have no room in a large text.
    val isBelow = hasFailed && BaanderTheme.hasLargeText
    Column(modifier.fillMaxWidth().swipedUp(onOpen).padding(start = 8.dp, top = 6.dp, end = 8.dp, bottom = 8.dp), Arrangement.spacedBy(8.dp)) {
        Row(horizontalArrangement = Arrangement.spacedBy(4.dp), verticalAlignment = Alignment.CenterVertically) {
            NowInStrip(playing, onOpen, Modifier.weight(1f))
            if (!hasFailed) StripButtons(playing) else if (!isBelow) TryAgain(playing)
        }
        if (isBelow) TryAgain(playing, Modifier.fillMaxWidth())
    }
}

@Composable
private fun StripButtons(playing: Playing) {
    val playback = playing.playback
    PlayButton(playback.playing, playing::toggle, large = false)
    if (playback.isSong) IconButton(Lucide.SkipForward, stringResource(R.string.next), playing::next, enabled = playback.canSkip)
    if (playback.isSpoken) SkipForward(playing)
}

@Composable
private fun NowInStrip(playing: Playing, onOpen: () -> Unit, modifier: Modifier) {
    val playback = playing.playback
    val status = statusOf(playback)
    val getting = playing.getting
    val name = playing.devices.activeName
    Well(modifier) {
        Row(
            Modifier
                .fillMaxWidth()
                .saying(getting?.message)
                .returnsHere()
                .clickable(onClickLabel = stringResource(R.string.playing_open), role = Role.Button, onClick = onOpen)
                .defaultMinSize(minHeight = 56.dp)
                .padding(start = 8.dp, top = 8.dp, end = 12.dp, bottom = 8.dp),
            Arrangement.spacedBy(10.dp),
            Alignment.CenterVertically,
        ) {
            Artwork(playback, Radius.Md, Modifier.size(40.dp))
            Column(Modifier.weight(1f)) {
                Text(playback.title, TextRole.BodySm, weight = 500, cut = true)
                if (getting != null) return@Column GettingLine(getting, TextRole.Caption)
                Text(
                    status ?: if (playback.remote && name.isNotEmpty()) stringResource(R.string.on_device, name) else playback.chapter.ifEmpty { playback.subtitle },
                    TextRole.Caption,
                    color = BaanderTheme.colors.wellSecondaryText,
                    cut = true,
                )
            }
        }
        if (playback.duration > 0) PositionLine(playing, Modifier.align(Alignment.BottomCenter))
    }
}

/** It moves while everything around it stays, so it alone is drawn again. */
@Composable
private fun PositionLine(playing: Playing, modifier: Modifier) {
    val colors = BaanderTheme.colors
    Box(
        modifier.padding(start = 12.dp, end = 12.dp, bottom = 3.dp).fillMaxWidth().height(2.dp).drawBehind {
            val corner = CornerRadius(size.height / 2)
            val stretch = stretchOf(playing.playback)
            val share = ((playing.position - stretch.start) / stretch.length).coerceIn(0.0, 1.0).toFloat()
            drawRoundRect(colors.inputBoundary, cornerRadius = corner, alpha = 0.45f)
            drawRoundRect(colors.primary, size = Size(size.width * share, size.height), cornerRadius = corner)
        },
    )
}

/** What the line of the position spans: a song, or the chapter of a book. Such a line begins anew with the next chapter. */
private data class Stretch(val start: Duration, val length: Duration)

/** The core learns the chapters of a book on another device a moment after it hears of the book. */
private fun stretchOf(playback: Playback) =
    if (playback.chapterLength > 0) Stretch(playback.chapterStart.seconds, playback.chapterLength.seconds) else Stretch(Duration.ZERO, playback.duration.seconds)

/** Where it plays, to be moved by a person. It reads the position itself, so that it alone is composed again while that changes. */
@Composable
internal fun PositionBar(playing: Playing, modifier: Modifier = Modifier) {
    val stretch = stretchOf(playing.playback)
    val name = stringResource(if (playing.playback.chapter.isEmpty()) DesignR.string.design_position else R.string.position_in_chapter)
    // A finger that holds the handle while the next chapter begins lets go of it.
    key(stretch) { SeekBar(playing.position - stretch.start, stretch.length, { playing.seek(stretch.start + it) }, modifier, label = name) }
}

/** The time in the whole of a book with chapters, with its length when [isWide]. */
@Composable
internal fun WholeTime(playing: Playing, isWide: Boolean, modifier: Modifier = Modifier) {
    val position = clock(playing.position)
    val length = clock(playing.playback.duration.seconds)
    val name = stringResource(R.string.time_in_book, position, length)
    Text(
        if (isWide) stringResource(R.string.time_of_length, position, length) else position,
        TextRole.MonoSm,
        modifier.semantics { contentDescription = name },
        BaanderTheme.colors.wellSecondaryText,
    )
}

/** The cover or the poster of what plays. A station shows its first letter, since the app loads pictures from the server only. */
@Composable
internal fun Artwork(playback: Playback, radius: Dp, modifier: Modifier) =
    Box(modifier.clip(RoundedCornerShape(radius)).background(BaanderTheme.colors.muted)) {
        when {
            playback.isStation -> InitialMark(playback.title)
            playback.isSpoken -> SpokenCover(playback.artworkUrl, playback.title, if (playback.episode) Lucide.Podcast else Lucide.BookHeadphones)
            else -> Cover(playback.artworkUrl, playback.title)
        }
    }

/** What keeps it from playing, or null. */
@Composable
internal fun statusOf(playback: Playback): String? {
    // Each song waits for a moment when it begins, which is not worth a word.
    val isLate by produceState(false, playback.waiting) {
        value = false
        if (playback.waiting) {
            delay(1.seconds)
            value = true
        }
    }
    return when {
        playback.preparing -> stringResource(R.string.playing_preparing)
        playback.reconnecting -> stringResource(R.string.playing_reconnecting)
        isLate -> stringResource(R.string.playing_waiting)
        else -> null
    }
}

@Composable
private fun Modifier.swipedUp(onSwipe: () -> Unit): Modifier {
    val swipe by rememberUpdatedState(onSwipe)
    return pointerInput(Unit) {
        var way = 0f
        detectVerticalDragGestures(onDragStart = { way = 0f }, onDragEnd = { if (way < -30.dp.toPx()) swipe() }) { change, by ->
            change.consume()
            way += by
        }
    }
}
