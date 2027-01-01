package app.baander.playing

import androidx.activity.compose.BackHandler
import androidx.compose.animation.core.EaseOut
import androidx.compose.animation.core.animate
import androidx.compose.animation.core.tween
import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.Orientation
import androidx.compose.foundation.gestures.draggable
import androidx.compose.foundation.gestures.rememberDraggableState
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxScope
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.movableContentOf
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Following
import app.baander.design.Answers
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.PlayButton
import app.baander.design.Radius
import app.baander.design.SkipButton
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Well
import app.baander.design.over
import app.baander.library.Ways
import app.baander.playback.service.Playback
import kotlin.math.roundToInt

/**
 * Lays what plays over the whole window of a phone while [isOpen], with the [part] a person has chosen. Back closes it, and so does a finger that drags it beyond its
 * middle or flings it down. From anywhere else it returns. [notices] lie above the player.
 */
@Composable
fun PlayingPage(
    playing: Playing,
    ways: Ways,
    part: Part,
    onPart: (Part) -> Unit,
    isOpen: Boolean,
    onClose: () -> Unit,
    queueOrLyrics: QueueOrLyrics,
    notices: @Composable BoxScope.() -> Unit,
) {
    // How far it is away, from 0 to 1.
    var away by remember { mutableFloatStateOf(if (isOpen) 0f else 1f) }
    var isHeld by remember { mutableStateOf(false) }
    LaunchedEffect(isOpen, isHeld) {
        if (!isHeld) animate(away, if (isOpen) 0f else 1f, animationSpec = tween(120, easing = EaseOut)) { value, _ -> away = value }
    }
    if (!isOpen && away == 1f) return
    BackHandler(isOpen, onClose)
    var height by remember { mutableIntStateOf(1) }
    val fling = with(LocalDensity.current) { 400.dp.toPx() }
    val title = stringResource(R.string.playing_title)
    Column(
        Modifier
            .fillMaxSize()
            .over()
            .onSizeChanged { height = it.height }
            // Outside the layer that moves, so that the finger's way and speed are those on the screen.
            .draggable(
                rememberDraggableState { by -> away = (away + by / height).coerceIn(0f, 1f) },
                Orientation.Vertical,
                onDragStarted = { isHeld = true },
                onDragStopped = { speed ->
                    if (speed > fling || speed > -fling && away > 0.5f) onClose()
                    isHeld = false
                },
            )
            .graphicsLayer { translationY = away * size.height }
            .background(BaanderTheme.colors.background)
            .semantics { paneTitle = title }
            .safeDrawingPadding(),
    ) {
        PlayingContent(playing, ways, part, onPart, onClose, queueOrLyrics, notices)
    }
}

@Composable
private fun PlayingContent(
    playing: Playing,
    ways: Ways,
    chosen: Part,
    onPart: (Part) -> Unit,
    onClose: () -> Unit,
    queueOrLyrics: QueueOrLyrics,
    notices: @Composable BoxScope.() -> Unit,
) {
    val playback = playing.playback
    val part = if (playing.hasList) chosen else Part.Artwork
    Column(Modifier.fillMaxSize()) {
        Row(Modifier.fillMaxWidth().defaultMinSize(minHeight = 52.dp).padding(horizontal = 4.dp), verticalAlignment = Alignment.CenterVertically) {
            IconButton(Lucide.ChevronDown, stringResource(R.string.close), onClose)
            Text(sourceOf(playing), TextRole.BodySm, Modifier.weight(1f), BaanderTheme.colors.mutedForeground, align = TextAlign.Center, cut = true)
            DevicesButton(playing)
        }
        val content = @Composable { modifier: Modifier ->
            Box(modifier) {
                if (part == Part.Artwork) {
                    BoxWithConstraints(Modifier.fillMaxSize().padding(horizontal = 24.dp, vertical = 8.dp), Alignment.Center) {
                        Artwork(playback, Radius.Lg, Modifier.size(minOf(maxWidth, maxHeight)))
                    }
                } else {
                    queueOrLyrics(part, ways, "")
                }
                Box(Modifier.align(Alignment.BottomCenter).padding(8.dp), content = notices)
            }
        }
        val controls = @Composable {
            val getting = playing.getting
            val across = Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 4.dp)
            Title(playing, ways)
            if (getting?.failed == true) {
                Answers(across) {
                    PutAway(playing)
                    TryAgain(playing, kind = ButtonKind.Primary)
                }
            } else {
                Transport(playing, across, Arrangement.SpaceBetween)
            }
            if (playback.remote) PlayHere(playing, Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 8.dp))
            when {
                getting != null -> if (!getting.failed) Box(across, Alignment.Center) { StopGetting(playing) }
                playback.isSpoken -> SpokenRow(playing, part, onPart)
                !playback.isVideo -> Parts(part, onPart)
            }
        }
        val window = LocalWindowInfo.current.containerDpSize
        if (window.width > window.height) {
            // Under each other the controls would leave the queue of a phone held sideways one row.
            Row(Modifier.weight(1f)) {
                content(Modifier.weight(1f).fillMaxHeight())
                Column(Modifier.weight(1f).fillMaxHeight().verticalScroll(rememberScrollState()), Arrangement.Center) { controls() }
            }
        } else {
            content(Modifier.weight(1f).fillMaxWidth())
            controls()
        }
    }
}

/** Draws the part of a song that is no artwork, and of a book its chapters for either part. A queue says where its songs are from. */
typealias QueueOrLyrics = @Composable (part: Part, ways: Ways, where: String) -> Unit

/** One for the page of a phone and the panel of a tablet, so that a person goes on where they were when the window changes. */
@Composable
fun rememberQueueOrLyrics(playing: Playing): QueueOrLyrics =
    remember(playing) { movableContentOf { part: Part, ways: Ways, where: String -> QueueOrLyrics(part, playing, ways, where) } }

/** A station has a sentence in its place, and a book or an episode its chapters. */
@Composable
private fun QueueOrLyrics(part: Part, playing: Playing, ways: Ways, where: String) {
    val playback = playing.playback
    val isSong = playback.isSong
    when {
        playback.isSpoken -> ChapterList(playing)
        part == Part.Lyrics -> if (isSong) Lyrics(playing, playback.id) else Without(stringResource(R.string.lyrics_station))
        isSong -> QueueList(playing, ways, where)
        else -> Without(stringResource(R.string.queue_station))
    }
}

/** Where it comes from, or on which other device it plays. */
@Composable
private fun sourceOf(playing: Playing): String = onDevice(playing) ?: when (playing.playback.kind) {
    "station" -> stringResource(R.string.kind_radio)
    "song" -> listName(playing)
    else -> ""
}

/** The other device that plays, or null while this one does. */
@Composable
internal fun onDevice(playing: Playing): String? =
    playing.devices.activeName.takeIf { playing.playback.remote && it.isNotEmpty() }?.let { stringResource(R.string.on_device, it) }

/** The album or the list that the songs are from. */
@Composable
internal fun listName(playing: Playing): String =
    playing.queue.name.ifEmpty { playing.playback.album }.let { if (it.isEmpty()) "" else stringResource(R.string.playing_from, it) }

@Composable
private fun Title(playing: Playing, ways: Ways) = Well(Modifier.padding(horizontal = 16.dp, vertical = 8.dp).fillMaxWidth()) {
    val playback = playing.playback
    val getting = playing.getting
    val quiet = BaanderTheme.colors.wellSecondaryText
    Column(Modifier.padding(start = 16.dp, top = 12.dp, end = 16.dp, bottom = 8.dp)) {
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text(playback.title, TextRole.Subtitle, cut = true, heading = true)
                if (playback.chapter.isNotEmpty()) {
                    Row(horizontalArrangement = Arrangement.spacedBy(12.dp), verticalAlignment = Alignment.CenterVertically) {
                        Text(playback.chapter, TextRole.BodySm, Modifier.weight(1f), quiet, cut = true)
                        WholeTime(playing, isWide = false)
                    }
                }
                Text(statusOf(playback).takeIf { getting == null } ?: playback.subtitle, TextRole.BodySm, color = quiet, cut = true)
                when {
                    getting != null -> GettingLine(getting, TextRole.BodySm, Modifier.padding(top = 4.dp))
                    playback.message.isNotEmpty() -> Text(playback.message, TextRole.Caption, Modifier.padding(top = 4.dp), quiet)
                }
            }
            if (playback.isSong) Favorite(playback, ways)
            if (playback.isSpoken) ToPage(playback, ways)
        }
        when {
            playback.live -> Text(
                stringResource(R.string.playing_live),
                TextRole.BodySm,
                Modifier.fillMaxWidth().padding(vertical = 14.dp),
                quiet,
                align = TextAlign.Center,
            )
            playback.canSeek -> PositionBar(playing)
        }
    }
}

@Composable
internal fun Favorite(playback: Playback, ways: Ways) {
    val favorite = remember(playback.id) { ways.music.favoriteOf("song", playback.id) }
    Following(favorite)
    val isFavorite = favorite.value?.isTrue("favorite") == true
    IconButton(
        Lucide.Star,
        stringResource(R.string.favorite),
        { ways.music.setFavorite("song", playback.id, !isFavorite) },
        on = isFavorite,
        solid = isFavorite,
    )
}

/** The five buttons of a song, a book or an episode in this [arrangement], or play and pause alone in the middle. */
@Composable
internal fun Transport(playing: Playing, modifier: Modifier, arrangement: Arrangement.Horizontal) {
    val playback = playing.playback
    val queue = playing.queue
    val isSong = playback.isSong
    val isSpoken = playback.isSpoken
    Row(modifier, if (isSong || isSpoken) arrangement else Arrangement.Center, Alignment.CenterVertically) {
        if (isSong) {
            IconButton(Lucide.Shuffle, stringResource(R.string.shuffle), playing::toggleShuffle, on = queue.shuffled)
            IconButton(Lucide.SkipBack, stringResource(R.string.previous), playing::previous, enabled = playback.canSkip)
        }
        if (isSpoken) {
            IconButton(Lucide.SkipBack, stringResource(R.string.previous_chapter), playing::previous, enabled = playback.canSeek)
            SkipBack(playing)
        }
        PlayButton(playback.playing, playing::toggle)
        if (isSpoken) {
            SkipForward(playing)
            val isLast = playback.chapterStart + playback.chapterLength >= playback.duration
            IconButton(Lucide.SkipForward, stringResource(R.string.next_chapter), playing::next, enabled = playback.canSkip && !isLast)
        }
        if (isSong) {
            IconButton(Lucide.SkipForward, stringResource(R.string.next), playing::next, enabled = playback.canSkip)
            val isOne = queue.repeat == "one"
            IconButton(
                if (isOne) Lucide.Repeat1 else Lucide.Repeat,
                stringResource(if (isOne) R.string.repeat_one else R.string.repeat),
                playing::toggleRepeat,
                on = queue.repeat != "off",
            )
        }
    }
}

@Composable
private fun SkipBack(playing: Playing) {
    val seconds = playing.spoken.skipBack.roundToInt()
    SkipButton(seconds, isBack = true, stringResource(R.string.skip_back, seconds), playing::skipBack, enabled = playing.playback.canSeek)
}

@Composable
internal fun SkipForward(playing: Playing) {
    val seconds = playing.spoken.skipForward.roundToInt()
    SkipButton(seconds, isBack = false, stringResource(R.string.skip_forward, seconds), playing::skipForward, enabled = playing.playback.canSeek)
}

/** What a book or an episode has in place of the three words, with the chapters in the place of the artwork. */
@Composable
private fun SpokenRow(playing: Playing, part: Part, onPart: (Part) -> Unit) =
    FlowRow(Modifier.fillMaxWidth().padding(start = 8.dp, end = 8.dp, bottom = 4.dp), Arrangement.SpaceEvenly) {
        val showsChapters = part != Part.Artwork
        SpokenTools(playing, showsChapters, { onPart(if (showsChapters) Part.Artwork else Part.Queue) }, withValues = true)
        if (playing.spoken.canReturnToMusic) BackToMusic(playing)
    }

/** Brings the playback of another device here, also from one that is lost. */
@Composable
internal fun PlayHere(playing: Playing, modifier: Modifier) {
    val devices = playing.devices
    if (devices.overridable) {
        Button(stringResource(R.string.play_here_anyway), playing::playHereAnyway, modifier, enabled = devices.connected && !devices.busy, role = TextRole.Body)
    } else {
        Button(stringResource(R.string.play_here), { playing.playHere() }, modifier, enabled = devices.mayMove, role = TextRole.Body)
    }
}

@Composable
private fun Parts(current: Part, onSelect: (Part) -> Unit) =
    Row(Modifier.fillMaxWidth().padding(start = 8.dp, end = 8.dp, bottom = 4.dp).selectableGroup()) {
        val colors = BaanderTheme.colors
        for (part in Part.entries) {
            val isCurrent = part == current
            Box(
                Modifier
                    .weight(1f)
                    .defaultMinSize(minHeight = 48.dp)
                    .background(if (isCurrent) colors.selected else Color.Transparent, RoundedCornerShape(Radius.Md))
                    .selectable(isCurrent, role = Role.Tab) { onSelect(part) },
                Alignment.Center,
            ) {
                Text(
                    stringResource(part.title),
                    TextRole.BodySm,
                    color = if (isCurrent) colors.foreground else colors.mutedForeground,
                    weight = if (isCurrent) 600 else 500,
                    align = TextAlign.Center,
                )
            }
        }
    }

@Composable
internal fun Without(text: String) =
    Text(text, TextRole.Body, Modifier.padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp), BaanderTheme.colors.mutedForeground)
