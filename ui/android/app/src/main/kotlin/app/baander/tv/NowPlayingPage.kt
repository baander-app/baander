package app.baander.tv

import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.focusable
import androidx.compose.foundation.gestures.animateScrollBy
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEvent
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.IconButton
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.MenuItem
import app.baander.design.Radius
import app.baander.design.Ring
import app.baander.design.SeekBar
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Tv
import app.baander.design.Well
import app.baander.design.clock
import app.baander.library.Cover
import app.baander.library.Ways
import app.baander.library.songMenu
import app.baander.playing.Playing
import app.baander.playing.statusOf
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch

/** The song or the station that plays, with its lyrics or the queue. Without [ways] nothing here leads to the library. */
@Composable
fun NowPlayingPage(playing: Playing, ways: Ways?) {
    val now = playing.playback
    if (!playing.isAnything) return Silence()
    var showsQueue by rememberSaveable { mutableStateOf(false) }
    val isSong = now.kind == "song"
    Row(Modifier.fillMaxSize().padding(PageSides, Tv.SafeAreaVertical), Arrangement.spacedBy(32.dp)) {
        Box(Modifier.size(300.dp).clip(RoundedCornerShape(Radius.Lg)).background(BaanderTheme.colors.muted)) { Cover(now.artworkUrl, now.title) }
        Column(Modifier.weight(1f)) {
            Text(now.title, TextRole.TitleLg, heading = true)
            Text(statusOf(now) ?: now.subtitle, TextRole.Body, Modifier.padding(top = 3.dp, bottom = 14.dp), BaanderTheme.colors.mutedForeground)
            when {
                now.live -> Text(stringResource(R.string.playing_live), TextRole.BodySm, Modifier.padding(bottom = 14.dp), BaanderTheme.colors.mutedForeground)
                now.canSeek -> Well(Modifier.fillMaxWidth()) {
                    SeekBar(playing.position, now.duration.seconds, playing::seek, Modifier.padding(horizontal = 16.dp).onOk(playing::toggle).spot("position"))
                }
            }
            FlowRow(Modifier.padding(top = 14.dp, bottom = 10.dp), Arrangement.spacedBy(12.dp), Arrangement.spacedBy(12.dp)) {
                if (now.canSkip) IconButton(Lucide.SkipBack, stringResource(R.string.previous), playing::previous, Modifier.spot("previous"))
                Button(
                    stringResource(if (now.playing) R.string.tv_pause else R.string.play),
                    playing::toggle,
                    Modifier.spot("toggle", Rank.First),
                    ButtonKind.Primary,
                    if (now.playing) Lucide.Pause else Lucide.Play,
                )
                if (now.canSkip) IconButton(Lucide.SkipForward, stringResource(R.string.tv_next), playing::next, Modifier.spot("next"))
                if (isSong) {
                    IconButton(Lucide.ListMusic, stringResource(R.string.part_queue), { showsQueue = !showsQueue }, Modifier.spot("queue"), on = showsQueue)
                }
            }
            if (isSong) Box(Modifier.weight(1f)) { if (showsQueue) QueueRows(playing, ways) else Lyrics(playing, now.id) }
        }
    }
}

@Composable
private fun Silence() = Column(Modifier.padding(PageSides, Tv.SafeAreaVertical)) {
    Text(stringResource(R.string.tv_now_playing), TextRole.TitleLg, heading = true)
    Text(stringResource(R.string.tv_silence), TextRole.Body, Modifier.padding(top = 8.dp), BaanderTheme.colors.mutedForeground)
}

@Composable
private fun QueueRows(playing: Playing, ways: Ways?) {
    val queue = playing.queue
    // A focused row has its ring outside.
    LazyColumn(Modifier.fillMaxSize(), rememberLazyListState(queue.index), PaddingValues(6.dp)) {
        itemsIndexed(queue.tracks) { index, song ->
            val remove = MenuItem(stringResource(R.string.queue_remove), isDestructive = true) { playing.remove(index) }
            ListRow(
                song.title,
                { playing.playAt(index) },
                Modifier.spot("song $index"),
                subtitle = song.text("artistName"),
                time = clock(song.number("length").seconds).takeIf { song.number("length") > 0 },
                isPlaying = index == queue.index,
                menu = ways?.let { { songMenu(it, song) + remove } },
            ) { Cover(song.artworkUrl, song.title) }
        }
    }
}

/** The lines follow the song by themselves, or stand from the first one on when nobody knows their time. */
@Composable
private fun Lyrics(playing: Playing, song: String) = key(song) {
    val lyrics = remember { playing.lyricsOf(song) }
    Following(lyrics)
    val text = lyrics.value
    val lines = text?.items("lines").orEmpty()
    when {
        !lyrics.reading.isAnswered -> Unit
        lines.isNotEmpty() -> TimedLines(playing, lines)
        text?.isTrue("hasText") == true -> PlainLyrics(text.text("plainLyrics"))
        else -> Quiet(stringResource(if (text?.isTrue("isInstrumental") == true) R.string.lyrics_instrumental else R.string.lyrics_none), Modifier.padding(top = 10.dp))
    }
}

@Composable
private fun TimedLines(playing: Playing, lines: List<Item>) {
    val times = remember(lines) { lines.map { it.number("timestamp").seconds } }
    val current by remember(times) { derivedStateOf { times.indexOfLast { it <= playing.position } } }
    val state = rememberLazyListState()
    LaunchedEffect(current) {
        if (current < 0) return@LaunchedEffect
        val height = snapshotFlow { state.layoutInfo.viewportSize.height }.first { it > 0 }
        state.animateScrollToItem(current, -height / 3)
    }
    // No key gets here, but a screen reader scrolls to the lines that are out of sight.
    LazyColumn(Modifier.fillMaxSize(), state) {
        itemsIndexed(lines) { index, line ->
            Text(
                line.text("content"),
                TextRole.Title,
                Modifier.padding(vertical = 6.dp).semantics { selected = index == current },
                if (index == current) BaanderTheme.colors.foreground else BaanderTheme.colors.mutedForeground,
            )
        }
    }
}

/** It takes the focus where it is longer than its place, because a remote scrolls nothing else. */
@Composable
private fun PlainLyrics(text: String) {
    val scroll = rememberScrollState()
    val scope = rememberCoroutineScope()
    val step = with(LocalDensity.current) { 120.dp.toPx() }
    var isFocused by remember { mutableStateOf(false) }
    val scrolls = { event: KeyEvent ->
        val by = if (event.key == Key.DirectionDown) step else if (event.key == Key.DirectionUp) -step else 0f
        val isDone = by > 0 && scroll.canScrollForward || by < 0 && scroll.canScrollBackward
        if (isDone && event.type == KeyEventType.KeyDown) scope.launch { scroll.animateScrollBy(by) }
        isDone
    }
    val takesFocus = Modifier.spot("lyrics").onFocusChanged { isFocused = it.isFocused }.onKeyEvent(scrolls).focusable()
    val ring = if (isFocused) BaanderTheme.colors.ring else Color.Transparent
    Box(Modifier.fillMaxSize().border(Ring.Width, ring, RoundedCornerShape(Radius.Md)).then(if (scroll.maxValue > 0) takesFocus else Modifier)) {
        Text(text, TextRole.Body, Modifier.verticalScroll(scroll).padding(10.dp))
    }
}
