package app.baander.playing

import androidx.compose.foundation.background
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.WindowInsets
import androidx.compose.foundation.layout.WindowInsetsSides
import androidx.compose.foundation.layout.fillMaxHeight
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.only
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawing
import androidx.compose.foundation.layout.width
import androidx.compose.foundation.layout.windowInsetsPadding
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.draw.dropShadow
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.RectangleShape
import androidx.compose.ui.graphics.shadow.Shadow
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.isTraversalGroup
import androidx.compose.ui.semantics.paneTitle
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.DpOffset
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.BesidePage
import app.baander.design.Tabs
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.over
import app.baander.library.Ways

private val PanelShadow = Shadow(radius = 21.dp, color = Color.Black.copy(alpha = 0.4f), offset = DpOffset(0.dp, 4.dp))

/** The queue or the lyrics at the side of a tablet, whichever [part] is, beside the page or [isOver] it. A book has its chapters there. */
@Composable
fun SidePanel(
    playing: Playing, ways: Ways, part: Part, onPart: (Part) -> Unit, queueOrLyrics: QueueOrLyrics, modifier: Modifier = Modifier, isOver: Boolean = false,
) = BesidePage {
    val colors = BaanderTheme.colors
    val isSpoken = playing.playback.isSpoken
    val title = stringResource(if (isSpoken) R.string.chapters else R.string.panel_title)
    val parts = listOf(Part.Queue, Part.Lyrics)
    Column(
        modifier
            .fillMaxHeight()
            .then(if (isOver) Modifier.over().dropShadow(RectangleShape, PanelShadow) else Modifier)
            .background(colors.sidebar)
            .drawBehind { drawRect(colors.border, size = Size(1.dp.toPx(), size.height)) }
            // A press on the panel is not one on the page below it.
            .pointerInput(Unit) { detectTapGestures {} }
            .semantics {
                paneTitle = title
                isTraversalGroup = true
            }
            .windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.End + WindowInsetsSides.Vertical))
            .width(336.dp),
    ) {
        if (isSpoken) {
            Text(title, TextRole.Subtitle, Modifier.padding(start = BaanderTheme.pageMargin, top = 20.dp, bottom = 8.dp), heading = true)
        } else {
            Tabs(parts.map { stringResource(it.title) }, parts.indexOf(part), { onPart(parts[it]) }, Modifier.padding(top = 8.dp))
        }
        Box(Modifier.weight(1f).fillMaxWidth()) { queueOrLyrics(part, ways, listName(playing)) }
    }
}
