package app.baander.tv

import androidx.compose.foundation.border
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.Spacer
import androidx.compose.foundation.layout.defaultMinSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.delete
import androidx.compose.runtime.Composable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.input.key.Key.Companion.Backspace
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.input.key.utf16CodePoint
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.design.BaanderTheme
import app.baander.design.Icon
import app.baander.design.Key
import app.baander.design.Lucide
import app.baander.design.Radius
import app.baander.design.Text
import app.baander.design.TextRole

/**
 * The [signs] that a remote can type, [columns] in a row, and below them a key that deletes. The [first] of them can have
 * the focus before anything else on the page. The signs of a real keyboard and the digits of a remote work too.
 */
@Composable
fun Keyboard(state: TextFieldState, signs: String, columns: Int, modifier: Modifier = Modifier, first: Rank = Rank.First, hasSpace: Boolean = false, most: Int = 200) {
    val type = { sign: String -> if (state.text.length < most) state.edit { append(sign) } }
    val delete = { state.edit { if (length > 0) delete(length - 1, length) } }
    val keys = Modifier.onKeyEvent { event ->
        val sign = event.utf16CodePoint.toChar().lowercaseChar()
        val isKnown = sign in signs || (hasSpace && sign == ' ')
        val isDelete = event.key == Backspace
        if (event.type == KeyEventType.KeyDown) {
            if (isDelete) delete()
            if (isKnown) type("$sign")
        }
        isKnown || isDelete
    }
    Column(modifier.then(keys), Arrangement.spacedBy(6.dp)) {
        // Large words need a row of their own.
        val isApart = hasSpace && LocalDensity.current.fontScale > 1.3f
        val rows = signs.chunked(columns)
        for ((index, row) in rows.withIndex()) {
            Row(Modifier.fillMaxWidth(), Arrangement.spacedBy(6.dp)) {
                for (sign in row) Key("$sign", { type("$sign") }, Modifier.weight(1f).spot("key $sign", if (sign == signs[0]) first else Rank.InOrder))
                val room = columns - row.length
                if (index == rows.lastIndex && room > 0) {
                    if (isApart) Spacer(Modifier.weight(room.toFloat())) else Words(hasSpace, type, delete, Modifier.weight(room.toFloat()))
                }
            }
        }
        if (isApart || rows.last().length == columns) Words(hasSpace, type, delete, Modifier)
    }
}

/** In the row of the last signs, where these leave room. */
@Composable
private fun Words(hasSpace: Boolean, type: (String) -> Unit, delete: () -> Unit, modifier: Modifier) = Row(modifier, Arrangement.spacedBy(6.dp)) {
    if (hasSpace) Key(stringResource(R.string.tv_key_space), { type(" ") }, Modifier.weight(1f).spot("key space"))
    Key(stringResource(R.string.tv_key_delete), delete, Modifier.weight(1f).spot("key delete"))
}

/** What the [Keyboard] has typed. It takes no focus, because no other keyboard belongs to it. */
@Composable
fun Typed(text: String, placeholder: String, modifier: Modifier = Modifier, icon: Lucide? = null) {
    val colors = BaanderTheme.colors
    Row(
        modifier
            .fillMaxWidth()
            .defaultMinSize(minHeight = 42.dp)
            .border(1.dp, colors.inputBoundary, RoundedCornerShape(Radius.Md))
            .padding(horizontal = 14.dp, vertical = 8.dp),
        Arrangement.spacedBy(10.dp),
        Alignment.CenterVertically,
    ) {
        if (icon != null) Icon(icon, color = colors.mutedForeground)
        val isEmpty = text.isEmpty()
        Text(if (isEmpty) placeholder else text, TextRole.Body, Modifier.weight(1f), if (isEmpty) colors.mutedForeground else colors.foreground)
    }
}

/** Letters, those of Danish, Norwegian and Swedish too, and digits. */
const val SEARCH_SIGNS = "abcdefghijklmnopqrstuvwxyzæøå1234567890"
const val ADDRESS_SIGNS = "abcdefghijklmnopqrstuvwxyz1234567890.:/-_[]"
const val DIGITS = "1234567890"
