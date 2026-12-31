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
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Deferred
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.SupervisorJob
import kotlinx.coroutines.async
import kotlinx.coroutines.cancel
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
    private val fileLimit: Duration = 60.seconds,
) : AutoCloseable {
    private val reading = CoroutineScope(SupervisorJob() + Dispatchers.Default)

    /** A thread of the browser view calls it and waits. It must not be the one that the client core works on, whose answers it needs. */
    fun answer(address: Uri, method: String): WebResourceResponse {
        val asked = "$address"
        return when {
            method != "GET" -> refused()
            asked.startsWith(ADDRESS) -> fileOfBook(asked.removePrefix(ADDRESS))
            asked == PAGE -> found("text/html", assets.open("host.html"))
            asked == "$ORIGIN/host.js" -> found("text/javascript", assets.open("host.js"))
            asked == "$ORIGIN/fonts.css" -> found("text/css", FONTS.byteInputStream())
            asked == "$ORIGIN/geist.ttf" -> found("font/ttf", font())
            else -> refused()
        }
    }

    /** Its head is there at once. The bytes follow while the browser view reads them. */
    private fun fileOfBook(path: String): WebResourceResponse {
        val head = runBlocking { withTimeoutOrNull(headLimit) { headOf(path) } } ?: return refused(404)
        val headers = head.item("headers")?.run { json.keys.associateWith(::text) }.orEmpty()
        return found(head.text("type"), AwaitedFile(reading.async { read(path) }), headers)
    }

    private suspend fun headOf(path: String): Item? = try {
        core.call<Item>("books.fileHead", "path" to path)
    } catch (_: ClientFailure) {
        null
    }

    private suspend fun read(path: String): ByteArray? = withTimeoutOrNull(fileLimit) {
        try {
            core.take("books.file", parametersOf("path" to path))
        } catch (_: ClientFailure) {
            null
        }
    }

    private fun found(type: String, body: InputStream, headers: Map<String, String> = emptyMap()): WebResourceResponse {
        val isText = type.startsWith("text/") || type.endsWith("xml")
        return WebResourceResponse(type, if (isText) "utf-8" else null, 200, "OK", headers, body)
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
        private const val FONTS = "@font-face { font-family: Geist; src: url(geist.ttf); font-weight: 100 900 }"
    }
}

/** The bytes of a file that are still on their way. Whoever reads them waits, and a file that does not come cannot be read. */
private class AwaitedFile(private val bytes: Deferred<ByteArray?>) : InputStream() {
    private val file by lazy {
        val read = try {
            runBlocking { bytes.await() }
        } catch (_: CancellationException) {
            null
        }
        ByteArrayInputStream(read ?: throw IOException("The file of the book did not come."))
    }

    override fun read(): Int = file.read()
    override fun read(buffer: ByteArray, offset: Int, length: Int): Int = file.read(buffer, offset, length)
    override fun close() = bytes.cancel()
}
