package app.baander.books

import android.content.Context
import android.webkit.WebResourceResponse
import androidx.core.net.toUri
import androidx.test.core.app.ApplicationProvider
import app.baander.FakeCore
import app.baander.client.FileReceiver
import app.baander.core.ClientCore
import java.io.IOException
import java.nio.ByteBuffer
import java.util.concurrent.CompletableFuture
import java.util.concurrent.LinkedBlockingQueue
import java.util.concurrent.TimeUnit.MILLISECONDS
import java.util.concurrent.TimeUnit.SECONDS
import kotlin.time.Duration.Companion.milliseconds
import kotlinx.coroutines.Job
import kotlinx.coroutines.awaitCancellation
import kotlinx.coroutines.currentCoroutineContext
import kotlinx.coroutines.job
import kotlinx.serialization.DeserializationStrategy
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertArrayEquals
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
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

    private fun files(core: ClientCore = this.core) = BookFiles(core, assets, font::inputStream, headLimit = 200.milliseconds)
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
    fun theTypefacesOfSimpleTextAreThereWithTheirRules() {
        val rules = text(ask("${BookFiles.ORIGIN}/fonts.css"))
        assertFalse("The engine looks at the rules of this sheet alone.", "@import" in rules)
        for (family in listOf("Literata Variable", "Atkinson Hyperlegible Next Variable")) {
            assertTrue(family, "font-family: '$family'" in rules)
            assertTrue(family, BookFiles.typefaces.values.any { it.jsonPrimitive.content == "\"$family\"" })
        }
        val files = Regex("""url\((.+?)\)""").findAll(rules).map { it.groupValues[1] }.toList()
        assertEquals("That of the interface, and those of both families.", 19, files.size)
        for (file in files.drop(1)) {
            val answer = ask("${BookFiles.ORIGIN}/$file")
            assertEquals(file, 200 to "font/woff2", answer.statusCode to answer.mimeType)
            assertEquals(file, "wOF2", answer.data.readNBytes(4).decodeToString())
        }
        assertEquals(404, ask("${BookFiles.ORIGIN}/other.woff2").statusCode)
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
    fun aPictureThatTheServerRefusesCannotBeRead() {
        core.answer("books.fileHead") { """{"type":"image/png","headers":{}}""" }
        val answer = ask("${BookFiles.ADDRESS}keeper/r1/r/9.png")
        assertThrows(IOException::class.java) { answer.data.read() }
    }

    /** The engine sees at once that a section without anything in it has failed. An error of its stream it hears of after 45 seconds. */
    @Test
    fun aSectionThatTheServerRefusesIsEmpty() {
        core.answer("books.fileHead") { """{"type":"application/xhtml+xml","headers":{}}""" }
        assertEquals("", text(ask("${BookFiles.ADDRESS}keeper/r1/9.xhtml")))
    }

    /** One that never answers, or only for the head of a file. [given] has the files that somebody reads, and what became of them. */
    private class SilentCore(private val known: ClientCore, private val hasHeads: Boolean) : ClientCore by known {
        val given = LinkedBlockingQueue<Pair<FileReceiver, Job>>()

        override suspend fun <Value> call(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Value =
            if (hasHeads) known.call(name, parameters, value) else awaitCancellation()

        override suspend fun receive(name: String, parameters: JsonObject, file: FileReceiver) {
            given += file to currentCoroutineContext().job
            awaitCancellation()
        }
    }

    @Test
    fun aCoreThatDoesNotAnswerHoldsTheBrowserViewForALimitedTime() {
        assertEquals(404, ask("${BookFiles.ADDRESS}keeper/r1/2.xhtml", core = SilentCore(core, hasHeads = false)).statusCode)
    }

    @Test
    fun aPictureIsReadWhileItArrives() {
        core.answer("books.fileHead") { """{"type":"image/png","headers":{}}""" }
        val slow = SilentCore(core, hasHeads = true)
        val files = files(slow)
        val section = "${BookFiles.ADDRESS}keeper/r1/2.xhtml"
        val answers = (1..5).map { files.answer("${BookFiles.ADDRESS}keeper/r1/r/$it.png".toUri(), "GET", section) }
        assertNull("Nobody reads it yet.", slow.given.poll(50, MILLISECONDS))
        val reading = answers.take(3).map { elsewhere { it.data.read(ByteArray(10)) } }
        val given = List(3) { slow.given.poll(5, SECONDS)!!.first }
        given.first().take(ByteBuffer.wrap(byteArrayOf(1, 2, 3)))
        assertEquals(3, CompletableFuture.anyOf(*reading.toTypedArray()).get(5, SECONDS))

        // Three wait for theirs, so the others make way: one after a while, and the next at once, which the core never hears of.
        assertThrows(IOException::class.java) { answers[3].data.read() }
        slow.given.clear()
        assertThrows(IOException::class.java) { answers[4].data.read() }
        assertNull(slow.given.poll(50, MILLISECONDS))
        assertEquals(setOf(4, 5).map { SectionPicture("${BookFiles.ADDRESS}keeper/r1/r/$it.png", section) }, files.pictures.next()!!.line)
        files.close()
    }

    @Test
    fun aPictureOfAStyleSheetNeverMakesWay() {
        core.answer("books.fileHead") { """{"type":"image/png","headers":{}}""" }
        val slow = SilentCore(core, hasHeads = true)
        val files = files(slow)
        repeat(5) { files.answer("${BookFiles.ADDRESS}keeper/r1/r/$it.png".toUri(), "GET", "${BookFiles.ADDRESS}keeper/r1/s/1.css") }
        val first = slow.given.poll(5, SECONDS)!!.first
        first.take(ByteBuffer.wrap(byteArrayOf(1)))
        assertEquals(4, List(4) { slow.given.poll(5, SECONDS) }.filterNotNull().size)
        files.close()
    }

    @Test
    fun aFileThatNobodyReadsAnyMoreIsNotAskedForAnyLonger() {
        core.answer("books.fileHead") { """{"type":"image/png","headers":{}}""" }
        val slow = SilentCore(core, hasHeads = true)
        val answer = ask("${BookFiles.ADDRESS}keeper/r1/r/1.png", core = slow)
        val (file, job) = slow.given.poll(5, SECONDS)!!
        answer.data.close()
        assertTrue(job.isCancelled)
        assertThrows(IOException::class.java) { file.take(ByteBuffer.wrap(byteArrayOf(1))) }
    }

    @Test
    fun theFilesThatAreOnTheirWayEndWithTheView() {
        core.answer("books.fileHead") { """{"type":"image/png","headers":{}}""" }
        val files = BookFiles(SilentCore(core, hasHeads = true), assets, font::inputStream)
        val answer = files.answer("${BookFiles.ADDRESS}keeper/r1/r/1.png".toUri(), "GET")
        files.close()
        assertThrows(IOException::class.java) { answer.data.read() }
    }

    @Test
    fun aBrowserViewIsTooOldByTheFirstNumberOfItsVersion() {
        assertEquals(listOf(true, true, false, false, false), listOf("99.0.4844.88", "132.0.1", "133.0.6943.137", "140.0", "an own build").map(::isTooOld))
    }
}
