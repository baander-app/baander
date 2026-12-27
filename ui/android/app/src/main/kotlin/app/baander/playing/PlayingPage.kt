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
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.selection.selectable
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.graphicsLayer
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Following
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.PlayButton
import app.baander.design.Radius
import app.baander.design.SeekBar
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Well
import app.baander.library.Ways
import app.baander.playback.service.Playback
import kotlin.time.Duration.Companion.seconds

/**
 * Lays what plays over the whole window while [isOpen]. Back closes it, and so does a finger that drags it beyond its
 * middle or flings it down. From anywhere else it returns. [notices] lie above the player.
 */
@Composable
fun PlayingPage(playing: Playing, ways: Ways, isOpen: Boolean, onClose: () -> Unit, notices: @Composable BoxScope.() -> Unit) {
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
        PlayingContent(playing, ways, onClose, notices)
    }
}

private enum class Part(val title: Int) {
    Artwork(R.string.part_artwork),
    Queue(R.string.part_queue),
    Lyrics(R.string.part_lyrics),
}

@Composable
private fun PlayingContent(playing: Playing, ways: Ways, onClose: () -> Unit, notices: @Composable BoxScope.() -> Unit) {
    val playback = playing.playback
    var chosen by rememberSaveable { mutableIntStateOf(0) }
    val part = if (playback.isVideo) Part.Artwork else Part.entries[chosen]
    Column(Modifier.fillMaxSize()) {
        Row(Modifier.fillMaxWidth().defaultMinSize(minHeight = 52.dp).padding(horizontal = 4.dp), verticalAlignment = Alignment.CenterVertically) {
            IconButton(Lucide.ChevronDown, stringResource(R.string.close), onClose)
            Text(sourceOf(playing), TextRole.BodySm, Modifier.weight(1f), BaanderTheme.colors.mutedForeground, align = TextAlign.Center, cut = true)
            DevicesButton(playing)
        }
        Box(Modifier.weight(1f).fillMaxWidth()) {
            when (part) {
                Part.Artwork -> BoxWithConstraints(Modifier.fillMaxSize().padding(horizontal = 24.dp, vertical = 8.dp), Alignment.Center) {
                    Artwork(playback, Radius.Lg, Modifier.size(minOf(maxWidth, maxHeight)))
                }
                Part.Queue -> if (playback.kind == "song") QueueList(playing, ways) else Without(stringResource(R.string.queue_station))
                Part.Lyrics -> if (playback.kind == "song") Lyrics(playing, playback.id) else Without(stringResource(R.string.lyrics_station))
            }
            Box(Modifier.align(Alignment.BottomCenter).padding(8.dp), content = notices)
        }
        Console(playing, ways)
        Transport(playing)
        if (playback.remote) PlayHere(playing)
        if (!playback.isVideo) Parts(part) { chosen = it.ordinal }
    }
}

/** Where it comes from, or on which other device it plays. */
@Composable
private fun sourceOf(playing: Playing): String {
    val playback = playing.playback
    val name = playing.devices.activeName
    val list = playing.queue.name.ifEmpty { playback.album }
    return when {
        playback.remote && name.isNotEmpty() -> stringResource(R.string.on_device, name)
        playback.kind == "station" -> stringResource(R.string.kind_radio)
        playback.kind == "song" && list.isNotEmpty() -> stringResource(R.string.playing_from, list)
        else -> ""
    }
}

@Composable
private fun Console(playing: Playing, ways: Ways) = Well(Modifier.padding(horizontal = 16.dp, vertical = 8.dp).fillMaxWidth()) {
    val playback = playing.playback
    val quiet = BaanderTheme.colors.wellSecondaryText
    Column(Modifier.padding(start = 16.dp, top = 12.dp, end = 16.dp, bottom = 8.dp)) {
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text(playback.title, TextRole.Subtitle, cut = true, heading = true)
                Text(statusOf(playback) ?: playback.subtitle, TextRole.BodySm, color = quiet, cut = true)
                if (playback.message.isNotEmpty()) Text(playback.message, TextRole.Caption, Modifier.padding(top = 4.dp), quiet)
            }
            if (playback.kind == "song") Favorite(playback, ways)
        }
        when {
            playback.live -> Text(
                stringResource(R.string.playing_live),
                TextRole.BodySm,
                Modifier.fillMaxWidth().padding(vertical = 14.dp),
                quiet,
                align = TextAlign.Center,
            )
            playback.canSeek -> SeekBar(playing.position, playback.duration.seconds, playing::seek)
        }
    }
}

@Composable
private fun Favorite(playback: Playback, ways: Ways) {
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

@Composable
private fun Transport(playing: Playing) {
    val playback = playing.playback
    val queue = playing.queue
    val isSong = playback.kind == "song"
    Row(
        Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 4.dp),
        if (isSong) Arrangement.SpaceBetween else Arrangement.Center,
        Alignment.CenterVertically,
    ) {
        if (isSong) {
            IconButton(Lucide.Shuffle, stringResource(R.string.shuffle), playing::toggleShuffle, on = queue.shuffled)
            IconButton(Lucide.SkipBack, stringResource(R.string.previous), playing::previous, enabled = playback.canSkip)
        }
        PlayButton(playback.playing, playing::toggle)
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

/** Brings the playback of another device here, also from one that is lost. */
@Composable
private fun PlayHere(playing: Playing) {
    val devices = playing.devices
    val modifier = Modifier.fillMaxWidth().padding(horizontal = 16.dp, vertical = 8.dp)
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
