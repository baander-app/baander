package app.baander.listening

import android.net.Uri
import androidx.activity.result.contract.ActivityResultContracts.OpenDocument
import androidx.annotation.StringRes
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.relocation.BringIntoViewRequester
import androidx.compose.foundation.relocation.bringIntoViewRequester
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
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.platform.LocalContext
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
import app.baander.core.parametersOf
import app.baander.design.Answers
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Field
import app.baander.design.Form
import app.baander.design.RadioRow
import app.baander.design.Sheet
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.Ways
import app.baander.listening.Subscribing.Request
import app.baander.playing.saying
import kotlinx.coroutines.Job
import kotlinx.serialization.json.jsonObject

/**
 * Has the server subscribe to a podcast, or to those of a list. It reads the feed before it answers, which can take 15 seconds, and the
 * file of a list can be on a slow server. The answer therefore also reaches an activity that Android has made again meanwhile.
 */
@Stable
class Subscribing(private val core: ClientCore, private val news: News) {
    enum class Request { Address, List }

    private var work: Job? = null

    /** What is on its way. Nothing else is sent until its answer is there. */
    var asked by mutableStateOf<Request?>(null)
        private set

    private var refusal by mutableStateOf<Pair<Request, String>?>(null)

    /** The show at the address, which the library may have had before. */
    var show by mutableStateOf<String?>(null)
        private set

    /** What becomes of the list, in a sentence. */
    var result by mutableStateOf<String?>(null)
        private set

    /** Why the last [request] came to nothing. */
    fun problemOf(request: Request): String? = refusal?.takeIf { it.first == request }?.second

    fun ask(address: String, library: String) = send(Request.Address) {
        show = core.call<Item>("podcasts.subscribe", "address" to address, "library" to library).text("show")
    }

    fun bring(file: ListFile, library: String) = send(Request.List) {
        result = Item(core.give("podcasts.bringList", parametersOf("library" to library), file.read()).jsonObject).text("message")
    }

    private fun send(request: Request, ask: suspend () -> Unit) {
        if (asked != null) return
        asked = request
        refusal = null
        work = news.work {
            try {
                ask()
            } catch (failure: ClientFailure) {
                refusal = request to failure.message
            }
            asked = null
        }
    }

    /** Nobody waits for the answer any more. */
    fun leave() {
        work?.cancel()
        asked = null
        refusal = null
        show = null
        result = null
    }
}

/** What the pages of podcasts offer besides the podcasts. What the member cannot do is null. */
class PodcastTools(
    val onSubscribe: (() -> Unit)? = null,
    /** Saves the subscriptions of the member as a file. */
    val onSave: (() -> Unit)? = null,
    /** How far the server is with the member's lists. */
    val lines: @Composable (Modifier) -> Unit = {},
)

/** The pages of podcasts in [content], and what lies over them. */
@Composable
fun Subscribable(ways: Ways, content: @Composable (PodcastTools) -> Unit) {
    val listening = ways.personal.listening
    val subscriptions = listening.subscriptions
    Following(subscriptions)
    val value = subscriptions.value
    val list = value?.item("list") ?: Item()
    val refused = list.items("refused")
    var isOpen by rememberSaveable { mutableStateOf(false) }
    var isShowingRefused by rememberSaveable { mutableStateOf(false) }
    val save = rememberSaving(ways)
    // It is known here what was said, because a line has another place in a page without podcasts and in each section.
    val present = listOf(list.text("waitingText"), list.text("refusedText")).map { it.isNotEmpty() }
    val said = Modifier.saying(present.takeIf { true in it })
    content(
        PodcastTools(
            if (value?.isTrue("canSubscribe") == true) ({ isOpen = true }) else null,
            if (value?.isTrue("canExport") == true) save else null,
        ) { ListLines(list, listening.lists, { isShowingRefused = true }, said, it) },
    )
    if (isOpen) SubscribeSheet(ways) { isOpen = false }
    if (isShowingRefused && refused.isNotEmpty()) RefusedSheet(refused, listening.lists::removeNote) { isShowingRefused = false }
    // The note can also go on another device. The next one does not open by itself.
    LaunchedEffect(value) { if (value != null && refused.isEmpty()) isShowingRefused = false }
}

/**
 * The buttons of the [tools] in the head of a page, or [below][isBelow] it, where they scroll with the page. A large text has no room
 * beside the title, and a phone has none for two buttons.
 */
@Composable
fun PodcastButtons(tools: PodcastTools, canSave: Boolean, isBelow: Boolean) {
    val isLarge = BaanderTheme.hasLargeText
    // It stands before the other button, which then keeps its place in every section.
    if (canSave && tools.onSave != null && isBelow == (isLarge || BaanderTheme.form != Form.Tablet)) {
        Button(stringResource(R.string.subscriptions_save), tools.onSave, kind = ButtonKind.Link)
    }
    if (tools.onSubscribe != null && isBelow == isLarge) SubscribeButton(tools.onSubscribe)
}

@Composable
private fun SubscribeButton(onSubscribe: () -> Unit) = Button(stringResource(R.string.subscribe), onSubscribe)

/**
 * Asks for the address of a podcast, and for the library where there are several. Then it leads to the show. A list of another app
 * goes to the same library, and its sentence then stands over the page.
 */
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
    val problem = subscribing.problemOf(Request.Address) ?: subscriptions.failure?.message.takeIf { library == null }
    val focus = remember { FocusRequester() }
    val files = LocalContext.current.applicationContext.contentResolver
    var file by rememberSaveable { mutableStateOf<Uri?>(null) }
    var chooserProblem by remember { mutableStateOf<String?>(null) }
    val choose = rememberChooser(remember { OpenDocument() }, { chooserProblem = it }) { file = it }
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
    LaunchedEffect(subscribing.result) {
        val result = subscribing.result ?: return@LaunchedEffect
        close()
        ways.personal.news.tell(result)
    }
    // When Android has ended the app meanwhile, the file is there before the libraries are.
    LaunchedEffect(file, library?.id) {
        val brought = file
        if (brought == null || library == null) return@LaunchedEffect
        file = null
        subscribing.bring(ListFile(files, brought), library.id)
    }
    Sheet(stringResource(R.string.subscribe_title), close) {
        Column(Modifier.padding(horizontal = 12.dp)) {
            Field(
                address,
                stringResource(R.string.subscribe_address),
                Modifier.focusRequester(focus).seenWith(problem),
                placeholder = "https://",
                error = problem,
                keyboardOptions = KeyboardOptions(KeyboardCapitalization.None, autoCorrectEnabled = false, KeyboardType.Uri, ImeAction.Go),
                onSubmit = subscribe,
            )
            Text(stringResource(R.string.list_text), TextRole.BodySm, Modifier.padding(top = 16.dp, bottom = 8.dp), BaanderTheme.colors.mutedForeground)
            val bring = {
                chooserProblem = null
                if (library != null && subscribing.asked == null) choose(AnyFile)
            }
            val listProblem = subscribing.problemOf(Request.List) ?: chooserProblem
            Column(Modifier.seenWith(listProblem)) {
                RequestButton(subscribing, Request.List, R.string.list_bring, R.string.list_bringing, bring)
                if (listProblem != null) {
                    Text(listProblem, TextRole.BodySm, Modifier.semantics { liveRegion = LiveRegionMode.Polite }.padding(top = 12.dp), BaanderTheme.colors.destructive)
                }
            }
        }
        if (libraries.size > 1) LibraryChoice(libraries, library) { chosen = it.id }
        Column(Modifier.padding(horizontal = 12.dp)) {
            Text(library?.text("sharedText").orEmpty(), TextRole.BodySm, Modifier.padding(top = 12.dp, bottom = 16.dp), BaanderTheme.colors.mutedForeground)
            Answers {
                Button(stringResource(R.string.cancel), close, role = TextRole.Body)
                RequestButton(subscribing, Request.Address, R.string.subscribe, R.string.subscribe_asking, subscribe, ButtonKind.Primary)
            }
        }
        LaunchedEffect(Unit) { focus.requestFocus() }
    }
}

/** Scrolls to something that has a [problem] to read, because in a low window it can be out of sight of the button that was pressed. */
@Composable
private fun Modifier.seenWith(problem: String?): Modifier {
    val place = remember { BringIntoViewRequester() }
    LaunchedEffect(problem) {
        if (problem == null) return@LaunchedEffect
        // The sentence has its place in the next frame.
        withFrameNanos {}
        place.bringIntoView()
    }
    return bringIntoViewRequester(place)
}

/** Few apps give the file of a list a type of its own, and a chooser for one type would hide the others. */
private val AnyFile = arrayOf("*/*")

/** Sends a [request] and says in [asking] that it is on its way, which a screen reader reads. Meanwhile the button for the other one is off. */
@Composable
private fun RequestButton(
    subscribing: Subscribing, request: Request, @StringRes label: Int, @StringRes asking: Int, onSend: () -> Unit, kind: ButtonKind = ButtonKind.Secondary,
) {
    val isAsked = subscribing.asked == request
    val isHeard = if (isAsked) Modifier.semantics { liveRegion = LiveRegionMode.Polite } else Modifier
    Button(stringResource(if (isAsked) asking else label), onSend, isHeard, kind, enabled = isAsked || subscribing.asked == null, role = TextRole.Body)
}

@Composable
private fun LibraryChoice(libraries: List<Item>, chosen: Item?, onChoose: (Item) -> Unit) {
    Text(stringResource(R.string.library), TextRole.BodySm, Modifier.padding(start = 12.dp, top = 16.dp), weight = 500)
    Column(Modifier.selectableGroup()) {
        for (library in libraries) RadioRow(library.title, library == chosen, { onChoose(library) })
    }
}
