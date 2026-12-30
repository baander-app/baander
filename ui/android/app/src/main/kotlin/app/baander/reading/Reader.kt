package app.baander.reading

import android.graphics.ImageDecoder
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.unit.IntSize
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.failing
import app.baander.core.parametersOf
import app.baander.core.perform
import app.baander.core.watch
import java.io.IOException
import java.nio.ByteBuffer
import java.time.OffsetDateTime
import java.time.format.DateTimeParseException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonObject

/** The state `reading.reader`: an open issue and where each of its pages in sight stands, in dp. */
@Serializable
data class Reader(
    val status: String = "opening",
    val issue: Item? = null,
    val busy: Boolean = false,
    val message: String = "",
    val mayRetry: Boolean = false,
    val page: Int = 1,
    val pageCount: Int = 1,
    /** "Pages 2 and 3 of 64" */
    val shownText: String = "",
    val before: Boolean = false,
    val after: Boolean = false,
    /** The member has turned to another page since the issue was opened. */
    val turned: Boolean = false,
    val twoPages: Boolean = false,
    val shifted: Boolean = false,
    val fitsWidth: Boolean = false,
    val zoom: Double = 1.0,
    /** A page is larger than the window. */
    val movable: Boolean = false,
    /** The last change moves to its place, and is not there at once. */
    val settles: Boolean = false,
    val sheets: List<Sheet> = emptyList(),
    val taps: Int = 0,
    val controlsRest: Long = 3_000,
) {
    val isReading get() = status == "reading"

    /** The pages that stand together. The shown ones have the [side] 0, those before them -1 and those after them 1. */
    @Serializable
    data class Sheet(
        val key: String,
        val side: Int,
        val offset: Float,
        val left: Float,
        val top: Float,
        val width: Float,
        val height: Float,
        val pages: List<Page>,
    )

    /** One page in its sheet. The server draws it in two widths, and [picture] and [sharpPicture] are 0 for one that is not there. */
    @Serializable
    data class Page(
        val page: Int,
        val left: Float,
        val width: Float,
        val picture: Int = 0,
        val sharpPicture: Int = 0,
        val problemText: String = "",
        val mayRetry: Boolean = false,
        val text: String = "",
    )
}

/** The state `reading.readerSearch`: the words that were looked for in the open issue, and the pages that have them. */
@Serializable
data class ReaderSearch(
    /** The issue has text. Without it the [message] says so. */
    val searchable: Boolean = false,
    val words: String = "",
    val loading: Boolean = false,
    val failed: Boolean = false,
    val message: String = "",
    val pages: List<Item> = emptyList(),
)

/** The page that somebody has turned to before they left the app, and when. Android keeps it. */
data class LeftPage(val page: Int, val at: Long) : java.io.Serializable

/**
 * An issue that is open until [close]. The client core turns, zooms and moves its pages, holds their pictures and reports
 * where the member stands. The issue opens at a [page] that a search has found, or with 0 where the member stopped. After
 * Android has ended the app it opens at the page that was [left], and no longer at the found one.
 */
@Stable
class ReaderModel(
    private val core: ClientCore,
    private val scope: CoroutineScope,
    private val id: String,
    page: Int,
    dates: JsonObject,
    private var left: LeftPage?,
) : AutoCloseable {
    private val watched = core.watch<Reader>("reading.reader", "issueId" to id, "page" to page.takeIf { it > 0 && left == null }, "dates" to dates)
    private var window: JsonObject? = null

    var reader by mutableStateOf(Reader())
        private set

    /** The search in this issue, which the core keeps until the issue is closed. */
    var search by mutableStateOf(ReaderSearch())
        private set

    private val watching = scope.launch {
        var isNew = true
        watched.failing { Reader("failed", message = it.message) }.collect {
            // Whatever was asked before the core had begun has found no reader.
            if (isNew) window?.let { window -> act("resize", window) }
            isNew = false
            val page = if (it.isReading) pageToGoBackTo(it) else null
            if (page == null) reader = it else goTo(page)
        }
    }

    private val searching = scope.launch {
        core.watch<ReaderSearch>("reading.readerSearch").failing { ReaderSearch() }.collect { search = it }
    }

    /** Asked once the issue is open. Somebody who has read on elsewhere since they left goes on from there. */
    private fun pageToGoBackTo(opened: Reader): Int? {
        val left = left ?: return null
        this.left = null
        val saved = opened.issue?.item("reading")?.text("updatedAt").orEmpty()
        return left.page.takeIf { it != opened.page && (timeOf(saved) ?: 0) <= left.at }
    }

    private fun timeOf(text: String): Long? = try {
        OffsetDateTime.parse(text).toInstant().toEpochMilli()
    } catch (_: DateTimeParseException) {
        null
    }

    /** Runs while the page can be seen. The core reports where the member stands as soon as it cannot. */
    suspend fun beSeen() {
        watched.show()
        try {
            awaitCancellation()
        } finally {
            watched.hide()
        }
    }

    /** The room for the pages in dp, and how many pixels one of those has. */
    fun resize(width: Float, height: Float, pixels: Float) {
        window = parametersOf("width" to width, "height" to height, "pixelRatio" to pixels).also { act("resize", it) }
    }

    fun turn(step: Int) = act("turn", "step" to step)
    fun goTo(page: Int) = act("goTo", "page" to page)

    /** What a key means, as the core names it. */
    fun press(key: String) = act("press", "key" to key)
    fun switchFit() = act("switchFit")
    fun shiftPairs() = act("shiftPairs")
    fun touch(phase: String, finger: Long, x: Float, y: Float, time: Long) =
        act("touch", "phase" to phase, "id" to finger, "x" to x, "y" to y, "time" to time, "mouse" to false)

    fun retryPage(page: Int) = act("retryPage", "page" to page)

    /** Looks for the [words] in this issue, also again after a failure. Without words the search ends. */
    fun find(words: String) = act("find", "q" to words)

    /** Reads an issue again that could not be opened. */
    fun retry() = watched.retry()

    private fun act(name: String, vararg parameters: Pair<String, Any?>) = act(name, parametersOf(*parameters))

    private fun act(name: String, parameters: JsonObject) {
        scope.launch {
            try {
                core.perform("reading.$name", parameters)
            } catch (_: ClientFailure) {
                // The issue is not open yet, or not any more.
            }
        }
    }

    /** How many pictures somebody waits for, those among them that are asked for after a rest. */
    var awaited = 0
        private set

    /**
     * The picture of a page in one of the widths that the server draws, made for a place of this [size] after a [rest] in
     * milliseconds. Null when it is gone.
     */
    suspend fun picture(page: Int, drawn: Int, size: IntSize, rest: Long): ImageBitmap? {
        awaited++
        try {
            delay(rest)
            val bytes = core.take("reading.picture", parametersOf("issueId" to id, "page" to page, "width" to drawn))
            return withContext(Dispatchers.Default) { decode(bytes, size) }
        } catch (_: ClientFailure) {
            return null
        } catch (_: IOException) {
            return null
        } finally {
            awaited--
        }
    }

    private fun decode(bytes: ByteArray, size: IntSize): ImageBitmap =
        ImageDecoder.decodeBitmap(ImageDecoder.createSource(ByteBuffer.wrap(bytes))) { decoder, picture, _ ->
            if (size.width < picture.size.width) decoder.setTargetSize(size.width, size.height)
        }.asImageBitmap()

    override fun close() {
        watching.cancel()
        searching.cancel()
    }
}
