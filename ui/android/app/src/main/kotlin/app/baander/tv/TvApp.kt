package app.baander.tv

import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveableStateHolder
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEvent
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onPreviewKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.res.stringResource
import app.baander.PersonalModels
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Form
import app.baander.design.Text
import app.baander.design.TextRole

/** The app on a TV, which belongs to a household. */
@Composable
fun TvApp(household: HouseholdModel, personalModels: PersonalModels) = BaanderTheme(form = Form.Tv) {
    val top = remember { TopPage() }
    Box(Modifier.fillMaxSize().background(BaanderTheme.colors.background).onPreviewKeyEvent { pressed(it, household, top) }) {
        val home = household.household ?: return@Box
        val member = home.active
        // Nobody else may see what one member has loaded.
        if (member == null) LaunchedEffect(Unit) { personalModels.forget() }
        val keyProblem = household.keyProblem
        when {
            keyProblem != null -> return@Box NoKeys(keyProblem)
            household.serverPages.isNotEmpty() -> ServerPages(household, top)
            household.pages.isNotEmpty() -> HouseholdPages(household, top)
        }
        if (member == null) return@Box
        key(member.id, household.turn) {
            // The pages of the member come back as they were when the ones over them are left.
            val kept = rememberSaveableStateHolder()
            var isFromPicker by remember { mutableStateOf(false) }
            if (household.serverPages.isNotEmpty() || household.pages.isNotEmpty()) {
                LaunchedEffect(Unit) { isFromPicker = household.serverPages.isEmpty() && household.pages.firstOrNull() == HouseholdPage.Who }
            } else {
                val personal = remember { personalModels.of(member.account, member.id to household.turn) }
                kept.SaveableStateProvider("pages") { TvShell(household, member, personal, top, isFromPicker) }
            }
        }
    }
}

@Composable
private fun NoKeys(reason: String) = Centered {
    Text(stringResource(R.string.start_no_keys_title), TextRole.TitleLg, heading = true)
    Refusal(reason)
}

/** Play and pause work on every page. Any other key goes on to what has the focus. */
private fun pressed(event: KeyEvent, household: HouseholdModel, top: TopPage): Boolean {
    if (event.type == KeyEventType.KeyDown) top.focus?.touched(moved = top.isRailFocused)
    val operation = when (event.key) {
        Key.MediaPlayPause -> "playback.toggle"
        Key.MediaPlay -> "playback.play"
        Key.MediaPause -> "playback.pause"
        else -> return false
    }
    if (event.type == KeyEventType.KeyDown && event.nativeKeyEvent.repeatCount == 0) household.playing.perform(operation)
    return true
}
