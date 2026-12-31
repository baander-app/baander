package app.baander.books

import android.content.Context
import android.webkit.WebResourceResponse
import androidx.core.net.toUri
import androidx.test.core.app.ApplicationProvider
import app.baander.FakeCore
import app.baander.core.ClientCore
import java.io.IOException
import kotlin.time.Duration.Companion.milliseconds
import kotlinx.coroutines.awaitCancellation
import kotlinx.serialization.DeserializationStrategy
import kotlinx.serialization.json.JsonObject
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

/** What the browser view gets for each address, and what it does not get. */
@RunWith(RobolectricTestRunner::class)
class BookFilesTest {
    private val core = FakeCore()
    private val assets = ApplicationProvider.getApplicationContext<Context>().assets
    private val font = byteArrayOf(0, 1, 0, 0)

    private fun files(core: ClientCore = this.core) = BookFiles(core, assets, font::inputStream, headLimit = 200.milliseconds, fileLimit = 200.milliseconds)
    private fun ask(address: String, method: String = "GET", core: ClientCore = this.core): WebResourceResponse = files(core).answer(address.toUri(), method)
    private fun text(answer: WebResourceResponse) = answer.data.readBytes().decodeToString()

    @Test
    fun theEngineComesFromTheAppWithTheFontOfSimpleText() {
        val page = ask(BookFiles.PAGE)
        assertEquals(200 to "text/html", page.statusCode to page.mimeType)
        val html = text(page)
        for (part in listOf("host.js", "fonts.css")) {
            assertTrue(html, part in html)
            assertEquals(200, ask("${BookFiles.ORIGIN}/$part").statusCode)
        }
        assertTrue("The page brings its own wall.", "default-src 'none'" in html)
        assertTrue(text(ask("${BookFiles.ORIGIN}/host.js")).length > 100_000)

        val address = Regex("""url\((.+?)\)""").find(text(ask("${BookFiles.ORIGIN}/fonts.css")))!!.groupValues[1]
        assertArrayEquals(font, ask("${BookFiles.ORIGIN}/$address").data.readBytes())
    }

    @Test
    fun aFileOfTheBookComesFromTheCoreWithItsHeaders() {
        core.answer("books.fileHead") { """{"type":"application/xhtml+xml","headers":{"Content-Security-Policy":"default-src 'none'","Cache-Control":"no-store"}}""" }
        core.pictures["keeper/r1/2.xhtml"] = "<html/>".encodeToByteArray()
        val answer = ask("${BookFiles.ADDRESS}keeper/r1/2.xhtml")
        assertEquals(200, answer.statusCode)
        assertEquals("application/xhtml+xml" to "utf-8", answer.mimeType to answer.encoding)
        assertEquals(mapOf("Content-Security-Policy" to "default-src 'none'", "Cache-Control" to "no-store"), answer.responseHeaders)
        assertEquals("<html/>", text(answer))
        assertEquals("""{"path":"keeper/r1/2.xhtml"}""", core.last("books.fileHead"))
        assertEquals("""{"path":"keeper/r1/2.xhtml"}""", core.last("books.file"))
    }

    @Test
    fun everythingElseIsRefusedAndTheCoreHearsNothingOfIt() {
        val refused = listOf(
            "https://books.baander.app/o.png", "http://book.invalid/host.html", "https://book.invalid.baander.app/host.html", "https://book.invalid:444/host.html",
            "${BookFiles.ORIGIN}/", "${BookFiles.ORIGIN}/index.html", "${BookFiles.ORIGIN}/host.html?x", "file:///android_asset/host.html",
            "content://media/external/images/1",
        )
        for (address in refused) {
            val answer = ask(address)
            assertEquals(address, 403 to "", answer.statusCode to text(answer))
        }
        assertEquals(403, ask("${BookFiles.ADDRESS}keeper/r1/2.xhtml", "POST").statusCode)
        assertEquals(emptyList<String>(), core.calls)
    }

    @Test
    fun aPathThatNoBookHasIsNotThere() {
        core.refuse("books.fileHead", "A book has no such file.", "not_found")
        assertEquals(404, ask("${BookFiles.ADDRESS}keeper/r1/../../secret").statusCode)
        assertEquals("Nobody asks for its bytes.", null, core.last("books.file"))
    }

    @Test
    fun aFileThatTheServerRefusesCannotBeRead() {
        core.answer("books.fileHead") { """{"type":"image/png","headers":{}}""" }
        val answer = ask("${BookFiles.ADDRESS}keeper/r1/r/9.png")
        assertThrows(IOException::class.java) { answer.data.read() }
    }

    /** One that never answers, or only for the head of a file. */
    private class SilentCore(private val known: ClientCore, private val hasHeads: Boolean) : ClientCore by known {
        override suspend fun <Value> call(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Value =
            if (hasHeads) known.call(name, parameters, value) else awaitCancellation()

        override suspend fun take(name: String, parameters: JsonObject): ByteArray = awaitCancellation()
    }

    @Test
    fun aCoreThatDoesNotAnswerHoldsTheBrowserViewForALimitedTime() {
        assertEquals(404, ask("${BookFiles.ADDRESS}keeper/r1/2.xhtml", core = SilentCore(core, hasHeads = false)).statusCode)
        core.answer("books.fileHead") { """{"type":"text/css","headers":{}}""" }
        val answer = ask("${BookFiles.ADDRESS}keeper/r1/s/1.css", core = SilentCore(core, hasHeads = true))
        assertThrows(IOException::class.java) { answer.data.read() }
    }

    @Test
    fun theFilesThatAreOnTheirWayEndWithTheView() {
        core.answer("books.fileHead") { """{"type":"text/css","headers":{}}""" }
        val files = BookFiles(SilentCore(core, hasHeads = true), assets, font::inputStream)
        val answer = files.answer("${BookFiles.ADDRESS}keeper/r1/s/1.css".toUri(), "GET")
        files.close()
        assertThrows(IOException::class.java) { answer.data.read() }
    }

    @Test
    fun aBrowserViewIsTooOldByTheFirstNumberOfItsVersion() {
        assertEquals(listOf(true, true, false, false, false), listOf("99.0.4844.88", "132.0.1", "133.0.6943.137", "140.0", "an own build").map(::isTooOld))
    }
}
