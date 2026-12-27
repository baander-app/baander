package app.baander.playing

import androidx.annotation.StringRes
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.saveable.listSaver
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import app.baander.R
import app.baander.shell.ShellLayout

/** What a person can look at of what plays. */
enum class Part(@param:StringRes val title: Int) {
    Artwork(R.string.part_artwork),
    Queue(R.string.part_queue),
    Lyrics(R.string.part_lyrics),
}

/**
 * What a person has open of what plays: on a phone the page over the window, on a tablet the panel, which has no
 * artwork. A window that changes from one to the other goes on with the same part.
 */
@Stable
class OpenPart private constructor(part: Part, isOver: Boolean, isBeside: Boolean) {
    var part by mutableStateOf(part)

    /** The page of a phone, or the panel over the page of a tablet. Both begin closed. */
    var isOver by mutableStateOf(isOver)

    /** The panel that stands beside the page, until a person closes it. */
    private var isBeside by mutableStateOf(isBeside)

    /** What the panel of a tablet shows, or null while it is closed. */
    fun inPanel(layout: ShellLayout): Part? = when (layout) {
        ShellLayout.Phone -> null
        ShellLayout.PanelOver -> part.takeIf { isOver && it != Part.Artwork }
        ShellLayout.PanelBeside -> (if (part == Part.Artwork) Part.Queue else part).takeIf { isBeside }
    }

    /** Opens the panel with this part, or closes it when it shows that already. */
    fun toggle(chosen: Part, layout: ShellLayout) {
        val opens = inPanel(layout) != chosen
        part = chosen
        if (layout == ShellLayout.PanelBeside) isBeside = opens else isOver = opens
    }

    /** The panel beside the page takes over what lay above it, and leaves nothing open for a narrower window. */
    fun standBeside() {
        if (isOver && part != Part.Artwork) isBeside = true
        isOver = false
    }

    companion object {
        operator fun invoke() = OpenPart(Part.Artwork, isOver = false, isBeside = true)

        val Saver = listSaver<OpenPart, Any>(
            save = { listOf(it.part.name, it.isOver, it.isBeside) },
            restore = { (part, isOver, isBeside) -> OpenPart(Part.valueOf(part as String), isOver as Boolean, isBeside as Boolean) },
        )
    }
}

@Composable
fun rememberOpenPart(layout: ShellLayout): OpenPart {
    val open = rememberSaveable(saver = OpenPart.Saver) { OpenPart() }
    LaunchedEffect(layout) { if (layout == ShellLayout.PanelBeside) open.standBeside() }
    return open
}
