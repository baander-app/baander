package app.baander.reading

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.BlendMode
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ColorFilter
import androidx.compose.ui.graphics.ColorMatrix
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.RadioRow
import app.baander.design.ReaderMarks
import app.baander.design.ReaderPaper
import app.baander.design.Sheet
import app.baander.design.SwitchRow
import app.baander.design.Text
import app.baander.design.TextRole

/** What a paper that the client core calls [key] does to the picture of a page, and the color that white has on it. */
internal enum class Paper(private val key: String, val filter: ColorFilter?, val swatch: Color) {
    Printed("printed", null, Color.White),
    Warm("warm", multiplied(ReaderPaper.Warm), ReaderPaper.Warm),
    Dimmed("dimmed", multiplied(ReaderPaper.Dimmed), ReaderPaper.Dimmed),
    Inverted("inverted", ColorFilter.colorMatrix(ColorMatrix(ReaderPaper.Inverted)), Color.Black),
    ;

    /** What is marked on a page has colors of its own on black. */
    val marks get() = if (this == Inverted) ReaderMarks.Inverted else ReaderMarks.Light

    companion object {
        fun of(key: String) = entries.firstOrNull { it.key == key } ?: Printed
    }
}

private fun multiplied(color: Color) = ColorFilter.tint(color, BlendMode.Modulate)

/** How the pages of every issue look on this device, and the direction of the open title where there is a choice. */
@Composable
internal fun ViewSheet(model: ReaderModel, onDismiss: () -> Unit) {
    val reader = model.reader
    val choices = reader.viewChoices
    val headings = reader.viewHeadings
    Sheet(stringResource(R.string.reader_view), onDismiss) {
        Choices(headings.layout, choices.layout, reader.layout, { model.setView("layout", it) })
        if (reader.twoPages) SwitchRow(stringResource(R.string.reader_shift_pairs), reader.shifted, { model.shiftPairs() }, Modifier.padding(horizontal = 4.dp))
        if (choices.direction.isNotEmpty()) Choices(headings.direction, choices.direction, reader.direction, model::setDirection)
        Choices(headings.fit, choices.fit, reader.fit, { model.setView("fit", it) })
        Choices(headings.paper, choices.paper, reader.paper, { model.setView("paper", it) }) { Paper.of(it).swatch }
    }
}

@Composable
private fun Choices(
    title: String,
    choices: List<Reader.ViewChoice>,
    chosen: String,
    onChoose: (String) -> Unit,
    swatchOf: (String) -> Color? = { null },
) {
    val quiet = BaanderTheme.colors.mutedForeground
    Text(title, TextRole.BodySm, Modifier.padding(start = 12.dp, top = 12.dp, end = 12.dp, bottom = 4.dp), quiet, weight = 600, heading = true)
    Column(Modifier.fillMaxWidth().selectableGroup()) {
        for ((value, label) in choices) RadioRow(label, value == chosen, { onChoose(value) }, swatch = swatchOf(value))
    }
}
