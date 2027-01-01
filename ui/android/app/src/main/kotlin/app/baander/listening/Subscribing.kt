package app.baander.listening

import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.selection.selectableGroup
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.liveRegion
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.unit.dp
import app.baander.Page
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.call
import app.baander.design.Answers
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Field
import app.baander.design.RadioRow
import app.baander.design.Sheet
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.Ways
import kotlinx.coroutines.Job

/**
 * Has the server subscribe to a podcast. It reads the feed before it answers, which can take 15 seconds, so the answer
 * also reaches an activity that Android has made again meanwhile.
 */
@Stable
class Subscribing(private val core: ClientCore, private val news: News) {
    private var asking: Job? = null
    var isAsking by mutableStateOf(false)
        private set

    /** Why there is no subscription to the address. */
    var problem by mutableStateOf<String?>(null)
        private set

    /** The show at the address, which the library may have had before. */
    var show by mutableStateOf<String?>(null)
        private set

    fun ask(address: String, library: String) {
        if (isAsking) return
        isAsking = true
        problem = null
        asking = news.work {
            try {
                show = core.call<Item>("podcasts.subscribe", "address" to address, "library" to library).text("show")
            } catch (failure: ClientFailure) {
                problem = failure.message
            }
            isAsking = false
        }
    }

    /** Nobody waits for the answer any more. */
    fun leave() {
        asking?.cancel()
        isAsking = false
        problem = null
        show = null
    }
}

/** The pages of podcasts. Their [content] gets what opens the sheet for a new one, or null where the member may not subscribe. */
@Composable
fun Subscribable(ways: Ways, content: @Composable (onSubscribe: (() -> Unit)?) -> Unit) {
    val subscriptions = ways.personal.listening.subscriptions
    Following(subscriptions)
    var isOpen by rememberSaveable { mutableStateOf(false) }
    content(if (subscriptions.value?.isTrue("canSubscribe") == true) ({ isOpen = true }) else null)
    if (isOpen) SubscribeSheet(ways) { isOpen = false }
}

@Composable
fun SubscribeButton(onSubscribe: () -> Unit) = Button(stringResource(R.string.subscribe), onSubscribe)

/** Asks for the address of a podcast, and for the library where there are several. Then it leads to the show. */
@Composable
private fun SubscribeSheet(ways: Ways, onClose: () -> Unit) {
    val listening = ways.personal.listening
    val subscribing = listening.subscribing
    val subscriptions = listening.subscriptions
    val libraries = subscriptions.value?.items("libraries").orEmpty()
    val address = rememberTextFieldState()
    var chosen by rememberSaveable { mutableStateOf("") }
    val library = libraries.firstOrNull { it.id == chosen } ?: libraries.firstOrNull()
    // A sheet that Android has opened again can be without the server.
    val problem = subscribing.problem ?: subscriptions.failure?.message.takeIf { library == null }
    val focus = remember { FocusRequester() }
    val subscribe = { if (library != null) subscribing.ask(address.text.toString(), library.id) }
    val close = {
        subscribing.leave()
        onClose()
    }
    LaunchedEffect(subscribing.show) {
        val show = subscribing.show ?: return@LaunchedEffect
        close()
        ways.open(Page.PodcastShow(show))
    }
    Sheet(stringResource(R.string.subscribe_title), close) {
        Column(Modifier.padding(horizontal = 12.dp)) {
            Field(
                address,
                stringResource(R.string.subscribe_address),
                Modifier.focusRequester(focus),
                placeholder = "https://",
                error = problem,
                keyboardOptions = KeyboardOptions(KeyboardCapitalization.None, autoCorrectEnabled = false, KeyboardType.Uri, ImeAction.Go),
                onSubmit = subscribe,
            )
        }
        if (libraries.size > 1) LibraryChoice(libraries, library) { chosen = it.id }
        Column(Modifier.padding(horizontal = 12.dp)) {
            Text(library?.text("sharedText").orEmpty(), TextRole.BodySm, Modifier.padding(top = 12.dp, bottom = 16.dp), BaanderTheme.colors.mutedForeground)
            Answers {
                Button(stringResource(R.string.cancel), close, role = TextRole.Body)
                // A screen reader says that it has begun.
                val isHeard = if (subscribing.isAsking) Modifier.semantics { liveRegion = LiveRegionMode.Polite } else Modifier
                val label = if (subscribing.isAsking) R.string.subscribe_asking else R.string.subscribe
                Button(stringResource(label), subscribe, isHeard, ButtonKind.Primary, role = TextRole.Body)
            }
        }
        LaunchedEffect(Unit) { focus.requestFocus() }
    }
}

@Composable
private fun LibraryChoice(libraries: List<Item>, chosen: Item?, onChoose: (Item) -> Unit) {
    Text(stringResource(R.string.library), TextRole.BodySm, Modifier.padding(start = 12.dp, top = 16.dp), weight = 500)
    Column(Modifier.selectableGroup()) {
        for (library in libraries) RadioRow(library.title, library == chosen, { onChoose(library) })
    }
}
