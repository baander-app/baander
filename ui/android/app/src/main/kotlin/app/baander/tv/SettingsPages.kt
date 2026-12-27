package app.baander.tv

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import androidx.lifecycle.compose.collectAsStateWithLifecycle
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.ListRow
import app.baander.design.Sheet
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.settings.soundNames

/** What belongs to the member who uses the TV, and below it what belongs to the TV. */
@Composable
fun SettingsPage(ways: TvWays, household: HouseholdModel, member: Member) {
    val withoutEffect by ways.personal.settings.withoutEffect.collectAsStateWithLifecycle()
    var isLeaving by remember { mutableStateOf(false) }
    var explains by remember { mutableStateOf(false) }
    Column(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(RowSpace).widthIn(max = 600.dp)) {
        Box(Modifier.padding(start = RowSides, bottom = 8.dp)) { PageHead(stringResource(R.string.settings)) }
        Refusal(household.problem, Modifier.padding(RowSides))
        if (household.household?.pins == true) {
            val state = stringResource(if (member.hasPin) R.string.tv_on else R.string.off)
            Setting("pin", stringResource(R.string.tv_settings_pin), state) { ways.open(NewPin) }
        }
        Setting("leave", stringResource(R.string.tv_settings_leave, member.name)) { isLeaving = true }
        Setting("server", stringResource(R.string.server_title), household.household?.server.orEmpty(), household::chooseServer)
        val names = withoutEffect.orEmpty()
        if (names.isNotEmpty()) Setting("sound", stringResource(R.string.tv_settings_sound), soundNames(names).joinToString()) { explains = true }
    }
    if (isLeaving) SignOutQuestion(member, household) { isLeaving = false }
    if (explains) {
        Sheet(stringResource(R.string.tv_settings_sound), { explains = false }) {
            Text(stringResource(R.string.no_effect_text), TextRole.Body, Modifier.padding(bottom = 12.dp), BaanderTheme.colors.mutedForeground)
            for (name in soundNames(withoutEffect.orEmpty())) Text(name, TextRole.Body)
            Button(stringResource(R.string.done), { explains = false }, Modifier.padding(top = 20.dp), ButtonKind.Primary)
        }
    }
}

@Composable
private fun Setting(name: String, title: String, value: String = "", onClick: () -> Unit) = ListRow(
    title,
    onClick,
    Modifier.spot(name),
    end = { if (value.isNotEmpty()) Text(value, TextRole.Body, color = BaanderTheme.colors.mutedForeground, cut = true) },
)

/** A new PIN, after the one that the member has. */
@Composable
fun NewPinPage(household: HouseholdModel, member: Member, onBack: () -> Unit) {
    // Each page begins without what went wrong on another one.
    LaunchedEffect(Unit) { household.forgetProblem() }
    val asksCurrent = remember { member.hasPin }
    var current by remember { mutableStateOf<String?>(null) }
    val problem = household.problem
    // The core says that one of the two is wrong, and nobody knows which one they have mistyped.
    LaunchedEffect(problem) { if (problem != null) current = null }
    Column(
        Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(PageSpace),
        Arrangement.spacedBy(20.dp),
        Alignment.CenterHorizontally,
    ) {
        val title = when {
            !asksCurrent -> R.string.tv_pin_set
            current == null -> R.string.tv_pin_current
            else -> R.string.tv_pin_new
        }
        PinPad(stringResource(title), problem, household.isBusy, { pin ->
            if (asksCurrent && current == null) {
                household.forgetProblem()
                current = pin
            } else {
                household.setPin(pin, current, onBack)
            }
        }) {
            if (asksCurrent) {
                // After that there is no PIN to ask for here.
                val remove = {
                    onBack()
                    household.forgetPin(member.id)
                }
                Button(stringResource(R.string.tv_pin_remove), remove, Modifier.spot("forgotten", Rank.Last), ButtonKind.Link)
            }
        }
    }
}
