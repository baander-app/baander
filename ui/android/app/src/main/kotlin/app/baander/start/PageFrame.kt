package app.baander.start

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.height
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.safeDrawingPadding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.layout
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.offset
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Form
import app.baander.design.Icon
import app.baander.design.Lucide
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole

/**
 * A page that asks for one thing. On a phone its [actions] stay at the lower edge, under the thumb and above the
 * keyboard. A wider window has them right under the [content], in a column of the width of a phone.
 */
@Composable
fun PageFrame(actions: @Composable ColumnScope.() -> Unit, content: @Composable ColumnScope.() -> Unit) {
    if (BaanderTheme.form == Form.Phone) {
        Column(Modifier.fillMaxSize().safeDrawingPadding()) {
            Column(
                Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(Space.Lg, Space.Md, Space.Lg, Space.Lg),
                content = content,
            )
            Column(Modifier.padding(Space.Lg, Space.Sm, Space.Lg, 12.dp), content = actions)
        }
    } else {
        Box(Modifier.fillMaxSize().safeDrawingPadding().verticalScroll(rememberScrollState()), Alignment.Center) {
            Column(Modifier.widthIn(max = 412.dp).padding(Space.Lg)) {
                content()
                Spacer(Modifier.height(Space.Lg))
                actions()
            }
        }
    }
}

/** Reaches this much further to both sides, as a row whose fill lies outside the edge of the text above it. */
fun Modifier.outdented(by: Dp = Space.Sm): Modifier = layout { measurable, constraints ->
    val side = by.roundToPx()
    val row = measurable.measure(constraints.offset(horizontal = 2 * side))
    layout(row.width - 2 * side, row.height) { row.place(-side, 0) }
}

@Composable
fun PageTitle(title: String, text: String) {
    Text(title, TextRole.TitleLg, Modifier.padding(bottom = 8.dp), heading = true)
    Text(text, TextRole.Body, Modifier.padding(bottom = 20.dp), BaanderTheme.colors.mutedForeground)
}

/** The buttons of a page stand below each other over its whole width. */
@Composable
fun PageAction(label: String, onClick: () -> Unit, isPrimary: Boolean = true, enabled: Boolean = true) {
    val kind = if (isPrimary) ButtonKind.Primary else ButtonKind.Secondary
    Button(label, onClick, Modifier.fillMaxWidth().padding(top = 8.dp), kind, enabled = enabled, role = TextRole.Body)
}

/** Says what is in the way and what to do about it. */
@Composable
fun ObstaclePage(title: String, text: String, actions: @Composable ColumnScope.() -> Unit) = PageFrame(actions) {
    Icon(Lucide.TriangleAlert, Modifier.padding(top = 72.dp, bottom = 20.dp), 40.dp, BaanderTheme.colors.destructive)
    PageTitle(title, text)
}
