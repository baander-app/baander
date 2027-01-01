package app.baander.notifications

import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import app.baander.R
import app.baander.core.Following
import app.baander.core.Item
import app.baander.design.BaanderTheme
import app.baander.design.BackBar
import app.baander.design.SectionTitle
import app.baander.design.Space
import app.baander.design.SwitchRow
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.Readable
import app.baander.library.rowPadding

/** The kinds of notifications, and for each of them how it comes to the member. */
@Composable
fun NotificationKindsPage(model: NotificationsModel, onBack: () -> Unit) {
    val kinds = model.kinds
    Following(kinds)
    Column(Modifier.fillMaxSize()) {
        BackBar(stringResource(R.string.notifications_choose), onBack)
        Readable(kinds) {
            Box(Modifier.fillMaxSize().verticalScroll(rememberScrollState()).padding(rowPadding)) {
                Column(Modifier.widthIn(max = NotificationWidth)) {
                    val pushNote = kinds.value?.text("pushNote").orEmpty()
                    if (pushNote.isNotEmpty()) Explanation(pushNote)
                    for (kind in kinds.rows) KindOfNotification(kind, model)
                }
            }
        }
    }
}

@Composable
private fun Explanation(text: String) =
    Text(text, TextRole.Body, Modifier.padding(start = Space.Sm, end = Space.Sm, bottom = Space.Sm), BaanderTheme.colors.mutedForeground)

@Composable
private fun KindOfNotification(kind: Item, model: NotificationsModel) {
    SectionTitle(kind.title, Modifier.padding(start = Space.Sm, top = Space.Md, end = Space.Sm))
    Explanation(kind.text("about"))
    for (channel in kind.items("channels")) {
        val choice = model.choice(kind.text("kind"), channel.text("channel"))
        val label = channel.text("label")
        // The same words stand below each kind.
        val name = stringResource(R.string.kind_channel, label, kind.title)
        SwitchRow(label, choice.value, { choice.choose(it) }, Modifier.semantics { contentDescription = name })
    }
}
