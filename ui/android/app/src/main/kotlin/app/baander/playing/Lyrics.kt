package app.baander.playing

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.wrapContentHeight
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.remember
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.selected
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.design.BaanderTheme
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.Readable
import app.baander.library.rowPadding
import kotlinx.coroutines.flow.first
import kotlin.time.Duration.Companion.seconds

/** The lyrics of a song: the lines in their time where that is known, otherwise the text. */
@Composable
internal fun Lyrics(playing: Playing, song: String) = key(song) {
    val lyrics = remember { playing.lyricsOf(song) }
    Following(lyrics)
    val text = lyrics.value
    Readable(lyrics) {
        val lines = text?.items("lines").orEmpty()
        when {
            lines.isNotEmpty() -> TimedLines(playing, lines)
            text?.isTrue("hasText") == true -> Text(
                text.text("plainLyrics"),
                TextRole.Body,
                Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(horizontal = BaanderTheme.pageMargin, vertical = 8.dp),
            )
            else -> Without(stringResource(if (text?.isTrue("isInstrumental") == true) R.string.lyrics_instrumental else R.string.lyrics_none))
        }
    }
}

/** Follows the song, unless a finger is moving the lines. A tap on a line plays from there. */
@Composable
private fun TimedLines(playing: Playing, lines: List<Item>) {
    val times = remember(lines) { lines.map { it.number("timestamp").seconds } }
    val current by remember(times) { derivedStateOf { times.indexOfLast { it <= playing.position } } }
    val state = rememberLazyListState()
    val colors = BaanderTheme.colors
    LaunchedEffect(current) {
        if (current < 0 || state.isScrollInProgress) return@LaunchedEffect
        val height = snapshotFlow { state.layoutInfo.viewportSize.height }.first { it > 0 }
        state.animateScrollToItem(current, -height / 3)
    }
    LazyColumn(Modifier.fillMaxSize(), state, rowPadding) {
        itemsIndexed(lines) { index, line ->
            val isAfterRest = index > 0 && times[index] - times[index - 1] > 9.5.seconds
            Text(
                line.text("content"),
                TextRole.Title,
                Modifier
                    .fillMaxWidth()
                    .padding(top = if (isAfterRest) Space.Md else 0.dp)
                    .clickable(role = Role.Button) { playing.seek(times[index]) }
                    .semantics { selected = index == current }
                    .heightIn(min = 48.dp)
                    .padding(horizontal = Space.Sm, vertical = 6.dp)
                    .wrapContentHeight(),
                if (index == current) colors.foreground else colors.mutedForeground,
            )
        }
    }
}
