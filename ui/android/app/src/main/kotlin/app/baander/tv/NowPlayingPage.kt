package app.baander.tv

import android.util.Log
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.size
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.failing
import app.baander.core.perform
import app.baander.core.watch
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.Radius
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.Tv
import app.baander.library.Cover
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.SharingStarted
import kotlinx.coroutines.flow.StateFlow
import kotlinx.coroutines.flow.stateIn
import kotlinx.coroutines.launch

/** What the TV plays, for whoever uses it. */
class PlayingHere(private val core: ClientCore, private val scope: CoroutineScope) {
    val playback: StateFlow<Item> = core.watch<Item>("playback").failing { Item() }.stateIn(scope, SharingStarted.WhileSubscribed(5000), Item())

    /** Nothing happens when nothing plays. */
    fun perform(operation: String) {
        scope.launch {
            try {
                core.perform(operation)
            } catch (failure: ClientFailure) {
                Log.w("Baander", "$operation: ${failure.message}")
            }
        }
    }
}

@Composable
fun NowPlayingPage(playing: PlayingHere) {
    val now by playing.playback.collectAsStateWithLifecycle()
    if (now.text("kind").isEmpty()) return Silence()
    Row(Modifier.fillMaxSize().padding(PageSides, Tv.SafeAreaVertical), Arrangement.spacedBy(32.dp)) {
        Box(Modifier.size(300.dp).clip(RoundedCornerShape(Radius.Lg)).background(BaanderTheme.colors.muted)) { Cover(now.artworkUrl, now.title) }
        Column(Modifier.weight(1f)) {
            Text(now.title, TextRole.TitleLg, heading = true)
            Text(now.text("subtitle"), TextRole.Body, Modifier.padding(top = 3.dp, bottom = 28.dp), BaanderTheme.colors.mutedForeground)
            Row(horizontalArrangement = Arrangement.spacedBy(12.dp)) {
                val plays = now.isTrue("playing")
                Button(
                    stringResource(if (plays) R.string.tv_pause else R.string.play),
                    { playing.perform("playback.toggle") },
                    Modifier.spot("toggle", Rank.First),
                    ButtonKind.Primary,
                    if (plays) Lucide.Pause else Lucide.Play,
                )
                if (now.isTrue("canSkip")) {
                    IconButton(Lucide.SkipForward, stringResource(R.string.tv_next), { playing.perform("playback.next") }, Modifier.spot("next"))
                }
            }
        }
    }
}

@Composable
private fun Silence() = Column(Modifier.padding(PageSides, Tv.SafeAreaVertical)) {
    Text(stringResource(R.string.tv_now_playing), TextRole.TitleLg, heading = true)
    Text(stringResource(R.string.tv_silence), TextRole.Body, Modifier.padding(top = 8.dp), BaanderTheme.colors.mutedForeground)
}
