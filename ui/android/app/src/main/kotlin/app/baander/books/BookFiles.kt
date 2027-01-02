package app.baander.books

import android.content.res.AssetManager
import android.net.Uri
import android.webkit.WebResourceResponse
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.call
import app.baander.core.parametersOf
import java.io.ByteArrayInputStream
import java.io.IOException
import java.io.InputStream
import java.io.SequenceInputStream
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CoroutineExceptionHandler
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.cancel
import kotlinx.coroutines.launch
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeoutOrNull

/**
 * Answers what the browser view asks for: the page of the engine from the [assets], the [font] of simple text, and the files
 * of the open book from the client core. Every other address is refused, and nothing of it reaches the network.
 */
internal class BookFiles(
    private val core: ClientCore,
    private val assets: AssetManager,
    private val font: () -> InputStream,
    private val headLimit: Duration = 10.seconds,
    val pictures: PictureLine = PictureLine(),
) : AutoCloseable {
    // A failure has ended its file, and there is nobody else to tell.
    private val reading = CoroutineScope(SupervisorJob() + Dispatchers.Default + CoroutineExceptionHandler { _, _ -> })

    /**
     * A thread of the browser view calls it and waits. It must not be the one that the client core works on, whose answers it
     * needs. The page that wants the file is its [referrer].
     */
    fun answer(address: Uri, method: String, referrer: String? = null): WebResourceResponse {
        val asked = "$address"
        return when {
            method != "GET" -> refused()
            asked.startsWith(ADDRESS) -> fileOfBook(asked, referrer.orEmpty())
            asked == PAGE -> found("text/html", assets.open("host.html"))
            asked == "$ORIGIN/host.js" -> found("text/javascript", assets.open("host.js"))
            asked == "$ORIGIN/fonts.css" -> found("text/css", SequenceInputStream(GEIST.byteInputStream(), assets.open("typefaces.css")))
            asked == "$ORIGIN/geist.ttf" -> found("font/ttf", font())
            asked.matches(TYPEFACE) -> typeface(asked.substringAfterLast('/'))
            else -> refused()
        }
    }

    /**
     * Its head is there at once, and the bytes follow while the browser view reads them. The client core ends a file that makes no
     * progress.
     */
    private fun fileOfBook(address: String, referrer: String): WebResourceResponse {
        val path = address.removePrefix(ADDRESS)
        val head = runBlocking { withTimeoutOrNull(headLimit) { headOf(path) } } ?: return refused(404)
        val type = head.text("type")
        // A style sheet cannot ask for its pictures again.
        val isPicture = type.startsWith("image/") && referrer.endsWith(".xhtml")
        val file = if (isPicture) picture(path, SectionPicture(address, referrer)) else ArrivingFile(isText(type)).also { arrive(path, it) }
        return found(type, file, head.item("headers")?.run { json.keys.associateWith(::text) }.orEmpty())
    }

    /** It is asked for once the browser view begins to read it, unless it has to make way at once. */
    private fun picture(path: String, picture: SectionPicture): ArrivingFile {
        var hasBegun = false
        val patience = { file: ArrivingFile ->
            pictures.patienceOf(file, picture).also {
                if (it <= Duration.ZERO || hasBegun) return@also
                hasBegun = true
                arrive(path, file) { pictures.leave(file) }
            }
        }
        return ArrivingFile(isText = false, patience, pictures::holds)
    }

    private fun arrive(path: String, file: ArrivingFile, onEnd: () -> Unit = {}) {
        val arriving = reading.launch { core.receive("books.file", parametersOf("path" to path), file) }
        arriving.invokeOnCompletion { file.end(hasFailed = it != null, onEnd) }
        file.onClose(arriving::cancel)
    }

    private suspend fun headOf(path: String): Item? = try {
        core.call<Item>("books.fileHead", "path" to path)
    } catch (_: ClientFailure) {
        null
    }

    private fun isText(type: String) = type.startsWith("text/") || type == "application/xhtml+xml"

    private fun found(type: String, body: InputStream, headers: Map<String, String> = emptyMap()) =
        WebResourceResponse(type, if (isText(type)) "utf-8" else null, 200, "OK", headers, body)

    /** A [file] of the other typefaces. The [assets] have them as they come, because the browser view reads their format. */
    private fun typeface(file: String): WebResourceResponse = try {
        found("font/woff2", assets.open(file))
    } catch (_: IOException) {
        refused(404)
    }

    private fun refused(status: Int = 403) =
        WebResourceResponse("text/plain", "utf-8", status, "Refused", emptyMap(), ByteArrayInputStream(ByteArray(0)))

    override fun close() = reading.cancel()

    companion object {
        /** No name below `invalid` is ever given to anybody, so an address that gets past this class leads nowhere. */
        const val ORIGIN = "https://book.invalid"
        const val PAGE = "$ORIGIN/host.html"

        /** The files of books are below it. */
        const val ADDRESS = "$ORIGIN/files/"
        const val SIMPLE_FONT = "Geist, sans-serif"

        /** The other typefaces of simple text, as the client core calls them. What they lack comes from [SIMPLE_FONT]. */
        val typefaces = parametersOf("serif" to "\"Literata Variable\"", "readable" to "\"Atkinson Hyperlegible Next Variable\"")

        private val TYPEFACE = Regex("${Regex.escape(ORIGIN)}/[a-z-]+\\.woff2")
        private const val GEIST = "@font-face { font-family: Geist; src: url(geist.ttf); font-weight: 100 900 }\n"
    }
}
