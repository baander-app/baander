package app.baander.playing

import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.BoxWithConstraints
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.layout.width
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.layout
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.Radius
import app.baander.design.SeekBar
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Well
import app.baander.design.returnsHere
import app.baander.library.Ways
import kotlin.time.Duration.Companion.seconds

private val WellWidth = 600.dp

/** The five buttons beside the well take this much, and a gap. */
private val SideWidth = 288.dp

/**
 * The music console along the lower edge of a tablet, with everything that the page of a phone offers. [shown] is what
 * the panel shows now, [onPart] opens or closes it, and [onOpen] opens what a press on the title leads to.
 */
@Composable
fun MusicConsole(playing: Playing, ways: Ways, shown: Part?, onPart: (Part) -> Unit, onOpen: (() -> Unit)?, modifier: Modifier = Modifier) {
    val playback = playing.playback
    Column(modifier) {
        if (playback.remote) Elsewhere(playing)
        BoxWithConstraints(Modifier.padding(start = 16.dp, top = 6.dp, end = 16.dp, bottom = 8.dp)) {
            // The well stands in the middle where the window leaves its two sides the same width.
            val isCentered = maxWidth >= WellWidth + SideWidth * 2
            Row(horizontalArrangement = Arrangement.spacedBy(16.dp), verticalAlignment = Alignment.CenterVertically) {
                val side = if (isCentered) Modifier.weight(1f) else Modifier
                Box(side, Alignment.CenterEnd) { Transport(playing, Modifier, Arrangement.spacedBy(4.dp)) }
                NowInWell(playing, ways, onOpen, isCentered, if (isCentered) Modifier.width(WellWidth) else Modifier.weight(1f))
                Row(side, Arrangement.spacedBy(4.dp)) {
                    if (!playback.isVideo) {
                        IconButton(Lucide.ListMusic, stringResource(R.string.part_queue), { onPart(Part.Queue) }, on = shown == Part.Queue)
                        IconButton(Lucide.FileText, stringResource(R.string.part_lyrics), { onPart(Part.Lyrics) }, on = shown == Part.Lyrics)
                    }
                    DevicesButton(playing)
                }
            }
        }
    }
}

/** Names the device that plays, beside the way to bring its playback here. */
@Composable
private fun Elsewhere(playing: Playing) = Row(
    Modifier.fillMaxWidth().padding(start = 16.dp, top = 6.dp, end = 16.dp),
    Arrangement.spacedBy(16.dp, Alignment.CenterHorizontally),
    Alignment.CenterVertically,
) {
    Text(onDevice(playing).orEmpty(), TextRole.BodySm, Modifier.weight(1f, fill = false), BaanderTheme.colors.mutedForeground)
    PlayHere(playing, Modifier)
}

@Composable
private fun NowInWell(playing: Playing, ways: Ways, onOpen: (() -> Unit)?, isWide: Boolean, modifier: Modifier) = Well(modifier) {
    val playback = playing.playback
    val quiet = BaanderTheme.colors.wellSecondaryText
    val leads = stringResource(if (playback.isVideo) R.string.playing_open else R.string.panel_toggle)
    val press = if (onOpen == null) Modifier else Modifier.returnsHere().clickable(onClickLabel = leads, role = Role.Button, onClick = onOpen)
    val hasStar = playback.kind == "song"
    Row(press.padding(horizontal = 16.dp, vertical = 8.dp), Arrangement.spacedBy(16.dp), Alignment.CenterVertically) {
        Artwork(playback, Radius.Md, Modifier.size(48.dp))
        Column(Modifier.weight(1f), horizontalAlignment = Alignment.CenterHorizontally) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                // As much on this side as the star takes on the other one, so that the title stands over the middle of the bar.
                Column(Modifier.weight(1f).padding(start = if (hasStar && isWide) 48.dp else 0.dp), horizontalAlignment = Alignment.CenterHorizontally) {
                    Text(playback.title, TextRole.BodySm, weight = 500, cut = true)
                    Text(statusOf(playback) ?: playback.message.ifEmpty { playback.subtitle }, TextRole.Caption, color = quiet, cut = true)
                }
                if (hasStar) Box(Modifier.overlapping()) { Favorite(playback, ways) }
            }
            when {
                playback.live -> Text(stringResource(R.string.playing_live), TextRole.BodySm, Modifier.padding(top = 4.dp), quiet, align = TextAlign.Center)
                playback.canSeek -> SeekBar(playing.position, playback.duration.seconds, playing::seek, Modifier.overlapping())
            }
        }
    }
}

/** Lets what a finger presses reach 10 dp beyond its line above and below, where the padding and the texts are. */
private fun Modifier.overlapping(): Modifier = layout { measurable, constraints ->
    val control = measurable.measure(constraints)
    val over = 10.dp.roundToPx()
    layout(control.width, control.height - 2 * over) { control.place(0, -over) }
}
