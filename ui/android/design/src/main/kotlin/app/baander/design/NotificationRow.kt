package app.baander.design

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp

/**
 * A notification in a list, with all of its [text], because no page shows more of it. One that [isUnread] has a bold title, and the word
 * before its [time]. A [hint] says what the app cannot do with it. Holding the row, or the Menu key, opens [menu].
 */
@Composable
fun NotificationRow(
    title: String,
    text: String,
    time: String,
    isUnread: Boolean,
    onClick: () -> Unit,
    modifier: Modifier = Modifier,
    hint: String = "",
    menu: (@Composable () -> List<MenuItem>)? = null,
) {
    val colors = BaanderTheme.colors
    val interactions = rememberInteractions()
    val itemMenu = rememberItemMenu(menu)
    val quiet = if (interactions.isFilled()) colors.stateMutedForeground else colors.mutedForeground
    Column(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = TouchSize)
            .item(interactions, onClick, itemMenu)
            .states(interactions, Look.of(colors))
            .padding(8.dp),
    ) {
        Text(title, TextRole.Body, weight = if (isUnread) 600 else TextRole.Body.weight)
        if (text.isNotEmpty()) Text(text, TextRole.BodySm, color = if (isUnread) colors.foreground else quiet)
        if (hint.isNotEmpty()) Text(hint, TextRole.BodySm, color = quiet)
        val state = if (isUnread) PassagePiece(stringResource(R.string.design_unread), isMatch = true) else null
        val at = time.takeIf { it.isNotEmpty() }?.let { PassagePiece(if (isUnread) " · $it" else it, isMatch = false) }
        PassageText(listOfNotNull(state, at), quiet)
        itemMenu?.Show()
    }
}
