package app.baander.shell

import androidx.compose.runtime.Composable
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.unit.dp
import app.baander.design.BaanderTheme
import app.baander.design.Form

/** What stands around the pages of an account in this window. */
enum class ShellLayout {
    /** The words of the kinds and the player strip along the lower edge. */
    Phone,

    /** A sidebar and the music console. The panel with the queue or the lyrics lies over the page. */
    PanelOver,

    /** The same with the panel beside the page. */
    PanelBeside,
}

/** The least width at which two covers still stand beside each other on a page between the sidebar and the panel. */
private val PanelBesideWidth = 1024.dp

@Composable
fun currentShellLayout(): ShellLayout {
    val window = LocalWindowInfo.current.containerDpSize
    return when {
        BaanderTheme.form != Form.Tablet -> ShellLayout.Phone
        window.width >= PanelBesideWidth && window.width > window.height -> ShellLayout.PanelBeside
        else -> ShellLayout.PanelOver
    }
}
