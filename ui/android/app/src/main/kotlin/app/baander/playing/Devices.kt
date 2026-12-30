package app.baander.playing

import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Form
import app.baander.design.IconButton
import app.baander.design.Lucide
import app.baander.design.RadioRow
import app.baander.design.Sheet
import app.baander.design.Text
import app.baander.design.TextRole

/** Opens the list of the person's devices. It is switched on while another one plays, and warns when that one is lost. */
@Composable
fun DevicesButton(playing: Playing, modifier: Modifier = Modifier) {
    var isOpen by rememberSaveable { mutableStateOf(false) }
    DevicesButton(playing, { isOpen = true }, modifier)
    if (isOpen) DevicesSheet(playing, { isOpen = false })
}

/** The button alone, for a page that keeps the list open while the button goes. */
@Composable
fun DevicesButton(playing: Playing, onOpen: () -> Unit, modifier: Modifier = Modifier) {
    val devices = playing.devices
    val icon = if (devices.unconfirmed || devices.isUncertain) Lucide.TriangleAlert else Lucide.Monitor
    IconButton(icon, stringResource(R.string.devices_play_on), onOpen, modifier, on = if (playing.playback.remote) true else null)
}

/** Moves playback to the device that a person chooses, or starts [start] there. Only the devices that can play it are named then. */
@Composable
fun DevicesSheet(playing: Playing, onClose: () -> Unit, start: Start? = null) {
    val devices = playing.devices
    val choices = if (start == null) devices.devices else devices.choicesFor(start.kind)
    Sheet(stringResource(R.string.play_on), onClose) {
        if (start != null) Words(start.title)
        for (device in choices) {
            RadioRow(
                if (device.local) thisDevice() else device.name,
                isChosen = start == null && device.active,
                {
                    onClose()
                    when {
                        start != null -> playing.startOn(device, start)
                        device.active -> Unit
                        device.local -> playing.playHere()
                        else -> playing.moveTo(device)
                    }
                },
                subtitle = lineOf(device, playing, isStart = start != null),
                enabled = if (start != null) devices.connected else device.active || devices.mayMove && device.compatible,
            )
        }
        if (choices.all(Device::local)) Words(stringResource(R.string.devices_no_other))
        if (start == null) Trouble(playing, onClose)
        if (devices.message.isNotEmpty()) Words(devices.message, BaanderTheme.colors.destructive)
    }
}

@Composable
private fun thisDevice() = stringResource(if (BaanderTheme.form == Form.Tablet) R.string.this_tablet else R.string.this_phone)

@Composable
private fun lineOf(device: Device, playing: Playing, isStart: Boolean): String? = when {
    device.id == playing.asked?.id -> stringResource(R.string.device_asked)
    !isStart && device.active && playing.isAnything -> stringResource(if (device.local) R.string.device_here else R.string.device_active)
    !isStart && !device.compatible -> stringResource(R.string.device_unable)
    device.local -> if (isStart) null else stringResource(R.string.play_here)
    device.kind == "tv" -> stringResource(R.string.device_tv)
    device.kind == "mobile" -> stringResource(R.string.device_mobile)
    device.kind == "browser" -> stringResource(R.string.device_app)
    else -> null
}

/** What stands in the way of playing here, with the way around it. */
@Composable
private fun Trouble(playing: Playing, onClose: () -> Unit) {
    val devices = playing.devices
    val act = { action: () -> Unit ->
        {
            onClose()
            action()
        }
    }
    if (!devices.connected) Words(stringResource(R.string.devices_disconnected))
    if (devices.isUncertain) {
        Words(stringResource(R.string.device_uncertain))
        Choice(stringResource(R.string.device_check), act { playing.checkDevice() }, enabled = devices.connected && !devices.busy)
    }
    if (devices.unconfirmed) {
        Words(if (devices.activeName.isEmpty()) stringResource(R.string.device_lost) else stringResource(R.string.device_lost_named, devices.activeName))
    }
    if (devices.overridable) {
        Words(stringResource(R.string.play_here_anyway_text))
        Choice(stringResource(R.string.play_here_anyway), act(playing::playHereAnyway), enabled = devices.connected && !devices.busy)
    }
    if (devices.resumable) Choice(stringResource(R.string.play_last_here), act { playing.playHere() }, enabled = devices.mayMove)
    if (devices.recovery.isNotEmpty()) Words(devices.recovery)
    if (devices.recoveryRetryable) Choice(stringResource(R.string.try_again), act { playing.retryRecovery() })
}

@Composable
private fun Words(text: String, color: Color = BaanderTheme.colors.mutedForeground) =
    Text(text, TextRole.BodySm, Modifier.padding(start = 12.dp, end = 12.dp, top = 4.dp, bottom = 8.dp), color)

@Composable
private fun Choice(text: String, onClick: () -> Unit, enabled: Boolean = true) =
    Button(text, onClick, Modifier.fillMaxWidth().padding(4.dp), ButtonKind.Secondary, enabled = enabled, role = TextRole.Body)
