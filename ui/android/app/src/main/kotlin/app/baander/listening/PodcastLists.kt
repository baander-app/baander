package app.baander.listening

import android.content.ActivityNotFoundException
import android.content.ContentResolver
import android.net.Uri
import android.provider.DocumentsContract
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.contract.ActivityResultContract
import androidx.activity.result.contract.ActivityResultContracts.CreateDocument
import androidx.compose.foundation.border
import androidx.compose.foundation.focusable
import androidx.compose.foundation.gestures.scrollBy
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.PaddingValues
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.heightIn
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.runtime.withFrameNanos
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusDirection
import androidx.compose.ui.focus.onFocusChanged
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.input.InputMode
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.input.key.KeyEventType
import androidx.compose.ui.input.key.key
import androidx.compose.ui.input.key.onKeyEvent
import androidx.compose.ui.input.key.type
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalFocusManager
import androidx.compose.ui.platform.LocalInputModeManager
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.design.Answers
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Radius
import app.baander.design.Ring
import app.baander.design.Sheet
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.library.Ways
import app.baander.start.outdented
import java.io.ByteArrayOutputStream
import java.io.IOException
import java.io.InputStream
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext

/** The server takes 4 MiB at most. One byte more tells the core that the file is too large, however much follows. */
private const val MOST_OF_A_LIST = 4 * 1024 * 1024 + 1

/** The name under which the subscriptions are saved. */
private const val LIST_NAME = "podcasts.opml"

/**
 * Android knows no type for OPML. With this one it leaves the ending where it is, and a second file in the same folder becomes
 * "podcasts (1).opml".
 */
private const val LIST_TYPE = "application/octet-stream"

/** The file at the [address] that a person has chosen for a list of podcasts. Another app has it, perhaps on a server of its own. */
class ListFile(private val files: ContentResolver, private val address: Uri) {
    /** What is in the file, or nothing when it cannot be read. The core has a sentence for that, as for a file that is too large. */
    suspend fun read(): ByteArray = withContext(Dispatchers.IO) {
        attempt { files.openInputStream(address)?.use { it.readAtMost(MOST_OF_A_LIST) } } ?: ByteArray(0)
    }

    /** Has the file hold the [bytes] and nothing else, and says whether that went well. They are null when there is nothing to write. */
    suspend fun write(bytes: ByteArray?): Boolean = withContext(Dispatchers.IO) {
        val isWritten = bytes != null && attempt { files.openOutputStream(address, "wt")?.use { it.write(bytes) } } != null
        if (!isWritten) removeEmpty()
        isWritten
    }

    /** Android has made the file before there is anything in it. One that somebody had before and chose to replace is kept. */
    private fun removeEmpty() {
        attempt { if (files.openFileDescriptor(address, "r")?.use { it.statSize } == 0L) DocumentsContract.deleteDocument(files, address) }
    }

    /** Whatever the app that has the file throws comes through to this one. The [work] never suspends, so no cancellation is among it. */
    private fun <Value> attempt(work: () -> Value): Value? = try {
        work()
    } catch (_: IOException) {
        null
    } catch (_: RuntimeException) {
        null
    }
}

private fun InputStream.readAtMost(most: Int): ByteArray {
    val bytes = ByteArrayOutputStream()
    val part = ByteArray(DEFAULT_BUFFER_SIZE)
    while (bytes.size() < most) {
        val count = read(part, 0, minOf(part.size, most - bytes.size()))
        if (count < 0) break
        bytes.write(part, 0, count)
    }
    return bytes.toByteArray()
}

/** What a member does with the podcasts of their lists, and with their subscriptions as a list. */
@Stable
class PodcastLists(private val core: ClientCore, private val news: News) {
    private val running = mutableMapOf<String, Job>()

    /** The server adds no more podcasts of the list. */
    fun stop() = once("stop") { core.perform("podcasts.endList", "part" to "waiting") }

    /** Nobody needs to read any more which podcasts could not be added. */
    fun removeNote() = once("remove note") { core.perform("podcasts.endList", "part" to "refused") }

    /** Fills the [file], and tells the [problem] when that fails. */
    fun save(file: ListFile, problem: String) = once("save") {
        val bytes = try {
            core.take("podcasts.exportList", parametersOf())
        } catch (_: ClientFailure) {
            null
        }
        if (!file.write(bytes)) news.tell(problem, isError = true)
    }

    /** A second press does nothing while the first is on its way. */
    private fun once(name: String, work: suspend () -> Unit) {
        if (running[name]?.isActive != true) running[name] = news.work(work)
    }
}

/**
 * Opens Android's chooser for a document, once for two presses. What a person picks also reaches an activity that Android has made
 * again meanwhile.
 */
@Composable
internal fun <Input> rememberChooser(contract: ActivityResultContract<Input, Uri?>, onProblem: (String) -> Unit, onPick: (Uri) -> Unit): (Input) -> Unit {
    var isOpen by remember { mutableStateOf(false) }
    val problem = stringResource(R.string.list_no_app)
    val chooser = rememberLauncherForActivityResult(contract) { picked ->
        isOpen = false
        if (picked != null) onPick(picked)
    }
    return { input ->
        if (!isOpen) {
            isOpen = true
            try {
                chooser.launch(input)
            } catch (_: ActivityNotFoundException) {
                isOpen = false
                onProblem(problem)
            }
        }
    }
}

/** Asks where the subscriptions go, and saves them there. */
@Composable
internal fun rememberSaving(ways: Ways): () -> Unit {
    val files = LocalContext.current.applicationContext.contentResolver
    val problem = stringResource(R.string.subscriptions_not_saved)
    val choose = rememberChooser(remember { CreateDocument(LIST_TYPE) }, { ways.personal.news.tell(it, isError = true) }) {
        ways.personal.listening.lists.save(ListFile(files, it), problem)
    }
    return { choose(LIST_NAME) }
}

/** What the server still has to add of a [list], and what it could not add. [said] has a screen reader say it. */
@Composable
internal fun ListLines(list: Item, lists: PodcastLists, onShow: () -> Unit, said: Modifier, modifier: Modifier = Modifier) = Column(modifier) {
    ListLine(list.text("waitingText"), stringResource(R.string.list_stop), lists::stop, said)
    ListLine(list.text("refusedText"), list.text("refusedAction"), onShow, said)
}

/**
 * A line without a [text] is not there. One that goes while its button has the focus stays until the next control has it. Otherwise the
 * keyboard would begin again at the top of the page.
 */
@Composable
private fun ListLine(text: String, action: String, onAction: () -> Unit, said: Modifier) {
    val isThere = text.isNotEmpty()
    val last = remember { arrayOf(text, action) }
    if (isThere) {
        last[0] = text
        last[1] = action
    }
    var hasFocus by remember { mutableStateOf(false) }
    if (!isThere && !hasFocus) return
    val focus = LocalFocusManager.current
    LaunchedEffect(isThere) {
        if (isThere) return@LaunchedEffect
        // The other line can come with this change.
        withFrameNanos {}
        if (!focus.moveFocus(FocusDirection.Next)) focus.clearFocus()
    }
    val words = @Composable { place: Modifier -> Text(last[0], TextRole.BodySm, place.then(said), BaanderTheme.colors.mutedForeground) }
    val button = @Composable { place: Modifier -> Button(last[1], onAction, place.onFocusChanged { hasFocus = it.isFocused }, ButtonKind.Link) }
    if (BaanderTheme.hasLargeText) {
        Column(Modifier.padding(bottom = 8.dp)) {
            words(Modifier)
            button(Modifier.outdented(20.dp))
        }
    } else {
        Row(Modifier.padding(bottom = 8.dp), verticalAlignment = Alignment.CenterVertically) {
            words(Modifier.weight(1f, fill = false))
            button(Modifier)
        }
    }
}

/** The podcasts that the server could not add, up to a thousand of them, each with the reason. */
@Composable
internal fun RefusedSheet(refused: List<Item>, onRemove: () -> Unit, onClose: () -> Unit) {
    val most = LocalWindowInfo.current.containerDpSize.height / 2
    Sheet(stringResource(R.string.list_refused_title), onClose) {
        val state = rememberLazyListState()
        LazyColumn(
            Modifier.fillMaxWidth().heightIn(max = most).scrolledByKeys(state).lineWhileMore(state),
            state,
            PaddingValues(horizontal = 12.dp),
        ) {
            items(refused) { podcast ->
                Column(Modifier.fillMaxWidth().semantics(mergeDescendants = true) {}.padding(vertical = 8.dp)) {
                    Text(podcast.title, TextRole.Body, weight = 600)
                    Text(podcast.text("message"), TextRole.BodySm, color = BaanderTheme.colors.mutedForeground)
                }
            }
        }
        Answers(Modifier.padding(start = 12.dp, top = 12.dp, end = 12.dp)) {
            Button(stringResource(R.string.close), onClose, role = TextRole.Body)
            Button(stringResource(R.string.list_remove_note), {
                onClose()
                onRemove()
            }, role = TextRole.Body)
        }
    }
}

/** A list without controls that is longer than its place takes the focus of a keyboard itself. The arrows scroll it, and lead on from its ends. */
@Composable
private fun Modifier.scrolledByKeys(list: LazyListState): Modifier {
    val isLong = list.canScrollForward || list.canScrollBackward
    if (!isLong || LocalInputModeManager.current.inputMode != InputMode.Keyboard) return this
    val scope = rememberCoroutineScope()
    val step = with(LocalDensity.current) { 120.dp.toPx() }
    var isFocused by remember { mutableStateOf(false) }
    val ring = if (isFocused) BaanderTheme.colors.ring else Color.Transparent
    return border(Ring.Width, ring, RoundedCornerShape(Radius.Md))
        .onFocusChanged { isFocused = it.isFocused }
        .onKeyEvent { event ->
            val by = if (event.key == Key.DirectionDown) step else if (event.key == Key.DirectionUp) -step else 0f
            val isMore = by > 0 && list.canScrollForward || by < 0 && list.canScrollBackward
            if (isMore && event.type == KeyEventType.KeyDown) scope.launch { list.scrollBy(by) }
            isMore
        }
        .focusable()
}
