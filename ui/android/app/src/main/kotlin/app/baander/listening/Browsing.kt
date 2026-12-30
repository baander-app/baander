package app.baander.listening

import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.ColumnScope
import androidx.compose.foundation.layout.FlowRow
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.widthIn
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.TextFieldState
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.core.ClientCore
import app.baander.core.LongList
import app.baander.core.WhileSeen
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.Field
import app.baander.design.Form
import app.baander.design.Lucide
import app.baander.design.RadioRow
import app.baander.design.Sheet
import app.baander.search.wordsAtPauses
import kotlinx.serialization.json.JsonObject

/** An order of a list, with its [key] in the client core. */
enum class Order(val key: String, @param:StringRes val title: Int) {
    Title("title_asc", R.string.order_title),
    Author("author_asc", R.string.order_author),
    Newest("added_desc", R.string.shelf_recently_added),
    NewestEpisode("latest_desc", R.string.order_newest_episode),
}

/**
 * The list [name] of the server, which somebody searches for words and puts into one of the [orders], if there are any. The
 * core writes its dates with these [dates].
 */
@Stable
class Browsed(private val core: ClientCore, private val name: String, val orders: List<Order> = emptyList(), private val dates: JsonObject? = null) {
    val field = TextFieldState()
    var words by mutableStateOf("")
        private set
    var order by mutableStateOf(orders.firstOrNull())
        private set
    var list by mutableStateOf(read())
        private set

    private fun read() = LongList(core, name, "q" to words, "sort" to order?.key, "dates" to dates, size = 48)

    fun showAllBy(order: Order) {
        field.setTextAndPlaceCursorAtEnd("")
        show("", order)
    }

    fun sortBy(order: Order) = show(words, order)

    /** Android has ended the app since, and the model with it. */
    fun restore(typed: String, order: Order?) {
        if (words.isNotEmpty() || field.text.isNotEmpty() || this.order != orders.firstOrNull()) return
        field.setTextAndPlaceCursorAtEnd(typed)
        show(typed.trim(), order)
    }

    suspend fun follow() = field.wordsAtPauses().collect { show(it, order) }

    private fun show(words: String, order: Order?) {
        if (words == this.words && order == this.order) return
        this.words = words
        this.order = order
        list = read()
    }
}

/** The field that looks for words in a list. */
@Composable
internal fun WordsOf(field: TextFieldState, hint: String, modifier: Modifier = Modifier) {
    val focus = LocalFocusManager.current
    Field(
        field,
        hint,
        Modifier.widthIn(max = 480.dp).then(modifier),
        showLabel = false,
        placeholder = hint,
        icon = Lucide.Search,
        keyboardOptions = KeyboardOptions(imeAction = ImeAction.Search),
        onSubmit = focus::clearFocus,
    )
}

/** A field with the buttons that go with it: beside each other on a tablet, and below it on a phone. */
@Composable
internal fun FieldAndButtons(field: @Composable (Modifier) -> Unit, buttons: @Composable () -> Unit) {
    if (BaanderTheme.form == Form.Tablet) {
        Row(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalAlignment = Alignment.CenterVertically) {
            field(Modifier.weight(1f, fill = false).fillMaxWidth())
            buttons()
        }
    } else {
        FlowRow(horizontalArrangement = Arrangement.spacedBy(8.dp), verticalArrangement = Arrangement.spacedBy(8.dp)) {
            field(Modifier.fillMaxWidth())
            buttons()
        }
    }
}

/** Says a choice, such as the order of a list, and opens a sheet with the others. */
@Composable
internal fun ChoiceButton(icon: Lucide, text: String, title: String, choices: @Composable ColumnScope.(onDone: () -> Unit) -> Unit) {
    var isOpen by rememberSaveable { mutableStateOf(false) }
    Button(text, { isOpen = true }, icon = icon)
    if (isOpen) Sheet(title, { isOpen = false }) { choices { isOpen = false } }
}

/** The field and the order of a list that is [browsed]. */
@Composable
internal fun BrowseHead(browsed: Browsed, hint: String) = FieldAndButtons({ WordsOf(browsed.field, hint, it) }) {
    val current = browsed.order ?: return@FieldAndButtons
    val title = stringResource(R.string.order)
    ChoiceButton(Lucide.ArrowUpDown, stringResource(R.string.order_of, stringResource(current.title)), title) { onDone ->
        for (order in browsed.orders) {
            RadioRow(stringResource(order.title), order == current, {
                onDone()
                browsed.sortBy(order)
            })
        }
    }
}

/** Keeps what somebody has typed and chosen for a [browsed] list, and looks for it. */
@Composable
internal fun Browsing(browsed: Browsed) {
    var typed by rememberSaveable { mutableStateOf("") }
    var order by rememberSaveable { mutableStateOf(browsed.order) }
    remember(browsed) { browsed.apply { restore(typed, order) } }
    LaunchedEffect(browsed) {
        snapshotFlow { browsed.field.text.toString() to browsed.order }.collect { (nowTyped, nowOrder) ->
            typed = nowTyped
            order = nowOrder
        }
    }
    WhileSeen(browsed, browsed::follow)
}
