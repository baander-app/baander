package app.baander.reading

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.FlowRow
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
import app.baander.design.Button
import app.baander.design.OptionButton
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
    Sheet(stringResource(R.string.reader_view), onDismiss, showsPage = true) {
        Options(headings.layout, choices.layout, reader.layout, { model.setView("layout", it) })
        if (reader.twoPages) ViewSwitch(stringResource(R.string.reader_shift_pairs), reader.shifted) { model.shiftPairs() }
        if (reader.offersText) ViewSwitch(stringResource(R.string.reader_as_text), reader.text != null, model::readAsText)
        if (reader.text != null) TextSizes(reader.text.sizeHeading, reader.text.sizeSteps, model::setTextSize)
        if (choices.direction.isNotEmpty()) Options(headings.direction, choices.direction, reader.direction, model::setDirection)
        // Pages that scroll have one size, and the text has one of its own.
        if (choices.fit.isNotEmpty()) Options(headings.fit, choices.fit, reader.fit.takeIf { reader.zoomText.isEmpty() }, { model.setView("fit", it) })
        Options(headings.paper, choices.paper, reader.paper, { model.setView("paper", it) }) { Paper.of(it).swatch }
    }
}

/** Buttons that belong together, below their [title]. They stand beside each other, so that the page above them can be seen. */
@Composable
internal fun ViewGroup(title: String, modifier: Modifier = Modifier, buttons: @Composable () -> Unit) {
    val quiet = BaanderTheme.colors.mutedForeground
    Text(title, TextRole.BodySm, Modifier.padding(start = 12.dp, top = 12.dp, end = 12.dp, bottom = 4.dp), quiet, weight = 600, heading = true)
    FlowRow(modifier.padding(horizontal = 12.dp), Arrangement.spacedBy(8.dp), Arrangement.spacedBy(8.dp)) { buttons() }
}

@Composable
internal fun TextSizes(title: String, steps: List<Reader.SizeStep>, onChoose: (Int) -> Unit) = ViewGroup(title) {
    for (step in steps) Button(step.label, { onChoose(step.size) }, enabled = step.possible)
}

/** One of the [choices] is the [chosen] one, unless something else says how the page looks now. */
@Composable
internal fun Options(title: String, choices: List<Reader.ViewChoice>, chosen: String?, onChoose: (String) -> Unit, swatchOf: (String) -> Color? = { null }) =
    ViewGroup(title, Modifier.selectableGroup()) {
        for ((value, label) in choices) OptionButton(label, value == chosen, { onChoose(value) }, swatch = swatchOf(value))
    }

@Composable
internal fun ViewSwitch(title: String, isOn: Boolean, onSwitch: (Boolean) -> Unit) =
    SwitchRow(title, isOn, onSwitch, Modifier.padding(start = 4.dp, top = 4.dp, end = 4.dp))
