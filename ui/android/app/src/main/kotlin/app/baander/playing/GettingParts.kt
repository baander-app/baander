package app.baander.playing

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.clearAndSetSemantics
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.text
import androidx.compose.ui.text.AnnotatedString
import androidx.compose.ui.text.style.TextAlign
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.playback.service.Getting
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.delay

/**
 * Has a screen reader say the text when its [news] are new, which can be its sentence or what it is about. The node is a live region
 * for one second only, since Android reports every new layout inside of one, and a number that changes makes one. A row that merges
 * its texts needs this itself.
 */
@Composable
internal fun Modifier.saying(news: Any?): Modifier {
    var said by remember { mutableStateOf<Any?>(null) }
    LaunchedEffect(news) {
        said = null
        delay(1.seconds)
        said = news
    }
    return semantics { if (news != null && news != said) liveRegion = LiveRegionMode.Polite }
}

/** How far the server is with the file of an episode, or why it does not come. For a screen reader it has no percentage. */
@Composable
internal fun GettingLine(getting: Getting, role: TextRole, modifier: Modifier = Modifier, align: TextAlign = TextAlign.Start) = Text(
    getting.text,
    role,
    modifier.saying(getting.message).clearAndSetSemantics { text = AnnotatedString(getting.message) },
    BaanderTheme.colors.wellSecondaryText,
    align = align,
)

@Composable
internal fun StopGetting(playing: Playing) = Button(stringResource(R.string.cancel), { playing.stopGetting() })

@Composable
internal fun TryAgain(playing: Playing, modifier: Modifier = Modifier, kind: ButtonKind = ButtonKind.Secondary) =
    Button(stringResource(R.string.try_again), { playing.tryAgain() }, modifier, kind)

@Composable
internal fun PutAway(playing: Playing, modifier: Modifier = Modifier) = Button(stringResource(R.string.not_now), { playing.stopGetting() }, modifier)
