package app.baander.books

import android.content.pm.ActivityInfo
import android.graphics.Bitmap
import android.graphics.Color
import android.view.View
import android.view.ViewGroup
import android.webkit.CookieManager
import android.webkit.WebView
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.TouchInjectionScope
import androidx.compose.ui.test.click
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isRoot
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.pinch
import androidx.compose.ui.test.swipe
import androidx.core.view.children
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.BaanderApplication
import app.baander.MainActivity
import app.baander.await
import app.baander.core.perform
import app.baander.forgetServer
import app.baander.platform.TestServer
import app.baander.platform.json
import java.io.ByteArrayOutputStream
import java.net.InetAddress
import java.net.ServerSocket
import java.net.SocketTimeoutException
import java.util.concurrent.CompletableFuture
import java.util.concurrent.CopyOnWriteArrayList
import java.util.concurrent.TimeUnit
import kotlin.time.Duration.Companion.seconds
import kotlinx.coroutines.runBlocking
import kotlinx.coroutines.withTimeout
import mockwebserver3.MockResponse
import mockwebserver3.RecordedRequest
import okio.Buffer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertNull
import org.junit.Assert.assertThrows
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeFalse
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** A book in the browser view of the device, with the real engine and client core and a server that sends its files. */
@RunWith(AndroidJUnit4::class)
class BookOnDeviceTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    @get:Rule
    val server = TestServer()

    private val app = ApplicationProvider.getApplicationContext<BaanderApplication>()

    /** The bodies of the places that the server was told, and what became of its bookmarks. */
    private val places = CopyOnWriteArrayList<String>()
    private val bookmarks = CopyOnWriteArrayList<String>()

    /** What the server sends for some of the files, in place of what it has. */
    private val files = mutableMapOf<String, () -> MockResponse>()

    /** A server that a book names and that nobody should connect to. */
    private val outside = ServerSocket(0, 1, InetAddress.getByName("127.0.0.1"))

    @Before
    fun signIn() {
        assumeFalse("Nobody reads books on a TV.", app.isTv)
        assumeTrue("The browser view of this device is too old.", browserProblem(app) == null)
        assumeTrue("A wide window shows two pages at a time.", app.resources.configuration.screenWidthDp < 900)
        server.respond = ::answer
        app.forgetServer()
        runBlocking {
            app.core.perform("server.set", "address" to server.address)
            app.core.perform("session.login", "email" to "anna@baander.app", "password" to "secret123")
        }
    }

    @After
    fun leaveNothingBehind() {
        outside.close()
        if (!app.isTv) app.forgetServer()
    }

    private fun open(work: (ActivityScenario<MainActivity>) -> Unit) = ActivityScenario.launch(MainActivity::class.java).use { scenario ->
        compose.await("Continue reading")
        compose.onNode(hasText("Fyrmesteren") and hasClickAction()).performClick()
        awaitPlace("Anden aften")
        work(scenario)
    }

    /** What a script in the engine's page gets, as JSON. */
    private fun evaluate(scenario: ActivityScenario<MainActivity>, script: String): String {
        val answer = CompletableFuture<String>()
        scenario.onActivity { it.window.decorView.browserView()!!.evaluateJavascript(script, answer::complete) }
        return answer.get(10, TimeUnit.SECONDS)
    }

    private fun View.browserView(): WebView? = this as? WebView ?: (this as? ViewGroup)?.children?.firstNotNullOfOrNull { it.browserView() }

    private fun isThere(label: String) = compose.onAllNodes(hasContentDescription(label, substring = true)).fetchSemanticsNodes().isNotEmpty()
    private fun awaitPlace(chapter: String) = compose.waitUntil(chapter, 30_000) { isThere("$chapter, ") }
    private fun words(text: String) = compose.onAllNodes(hasText(text, substring = true)).fetchSemanticsNodes().isNotEmpty()
    private fun awaitWords(text: String) = compose.waitUntil(text, 20_000) { words(text) }
    private fun back(scenario: ActivityScenario<MainActivity>) = scenario.onActivity { it.onBackPressedDispatcher.onBackPressed() }

    /** A finger on the pages goes to the browser view below them. */
    private fun touch(gesture: TouchInjectionScope.() -> Unit) = compose.onAllNodes(isRoot()).onFirst().performTouchInput(gesture)

    /** Presses a control. They go away after three seconds, and a tap in the middle brings them back. */
    private fun press(label: String) {
        val control = compose.onAllNodes((hasContentDescription(label) or hasText(label)) and hasClickAction())
        if (control.fetchSemanticsNodes().isEmpty()) touch { click(center) }
        compose.waitUntil(label, 10_000) { control.fetchSemanticsNodes().isNotEmpty() }
        control.onFirst().performClick()
    }

    private fun picture(): Bitmap = InstrumentationRegistry.getInstrumentation().uiAutomation.takeScreenshot().copy(Bitmap.Config.ARGB_8888, false)

    /** How much of the middle of the screen has this color. */
    private fun shareOf(color: Int): Float {
        val screen = picture()
        val pixels = IntArray(screen.width * (screen.height / 2)).also { screen.getPixels(it, 0, screen.width, 0, screen.height / 4, screen.width, screen.height / 2) }
        return pixels.count { it == color } / pixels.size.toFloat()
    }

    @Test
    fun aBookOpensWhereItWasLeftInTheColorsOfItsPublisherAndASwipeTurnsIt() = open { scenario ->
        compose.waitUntil("the color of the page", 20_000) { shareOf(PAPER) > 0.3f }
        val before = place()
        touch { swipe(Offset(width * 0.8f, centerY), Offset(width * 0.3f, centerY), durationMillis = 120) }
        compose.waitUntil("another place", 10_000) { place() != before && place().isNotEmpty() }
        compose.waitUntil("the server hears it", 10_000) { places.isNotEmpty() }
        assertTrue(places.last(), "\"section\":2" in places.last())

        touch { click(Offset(20f, centerY)) }
        compose.waitUntil("the first place", 10_000) { place() == before }
        back(scenario)
        compose.await("Continue reading")
    }

    /** What a screen reader hears of the place in sight. */
    private fun place() = compose.onAllNodes(hasContentDescription("aften, ", substring = true)).fetchSemanticsNodes().firstOrNull()
        ?.config?.getOrElse(SemanticsProperties.ContentDescription) { emptyList() }?.firstOrNull().orEmpty()

    @Test
    fun nothingInABookRunsOrReachesTheNetwork() = open { scenario ->
        press("Contents and bookmarks")
        press("Tredje aften")
        awaitWords("Her er intet at se.")
        Thread.sleep(3_000)
        assertEquals("Only what the prepared book holds is asked for.", emptySet<String>(), server.requests.map { it.url.encodedPath }.filter { "/files/" in it }.toSet() - FILES)
        assertFalse("A script has written into the page.", words("Den har kørt"))
        outside.soTimeout = 1
        assertThrows("The hint of a book has made a connection.", SocketTimeoutException::class.java) { outside.accept() }
        assertEquals("\"undefined\"", evaluate(scenario, "typeof RTCPeerConnection"))
        assertNull(CookieManager.getInstance().getCookie(BookFiles.PAGE))
        assertFalse(CookieManager.getInstance().acceptCookie())
    }

    @Test
    fun aPartThatCannotBeLoadedSaysSoAtOnce() {
        files["3.xhtml"] = { MockResponse(code = 500) }
        open {
            press("Contents and bookmarks")
            press("Tredje aften")
            compose.waitUntil("the sentence", 10_000) { words("could not be loaded") }
        }
    }

    /** They stand in the section before the one that opens, which the engine prepares with it. */
    @Test
    fun picturesThatDoNotComeKeepNobodyElseWaiting() {
        files["1.xhtml"] = { page((1..40).joinToString("") { """<p><img src="r/$it.png"/></p>""" }) }
        files["3.xhtml"] = { page("<p>Her er intet at se.</p>") }
        for (number in 1..40) files["r/$number.png"] = { MockResponse.Builder().addHeader("Content-Type", "image/png").headersDelay(1, TimeUnit.MINUTES).build() }
        open {
            compose.waitUntil("some of the pictures", 10_000) { server.requests.any { "/r/" in it.url.encodedPath } }
            runBlocking { withTimeout(10.seconds) { app.core.perform("books.setRead", "bookId" to "other", "read" to true) } }
            press("Contents and bookmarks")
            press("Tredje aften")
            awaitWords("Her er intet at se.")
        }
    }

    /** More than the browser view has threads, and each slower than it waits for one. In the end the page has them all. */
    @Test
    fun slowPicturesComeOneAfterTheOther() {
        val picture = ByteArrayOutputStream().also { Bitmap.createBitmap(8, 8, Bitmap.Config.ARGB_8888).compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray()
        files["3.xhtml"] = { page("<p>Her er intet at se.</p>") }
        files["1.xhtml"] = {
            page((1..8).joinToString("") { """<p><img src="r/$it.png"/></p>""" } + """<svg xmlns="http://www.w3.org/2000/svg" width="9" height="9"><image href="r/9.png" width="9" height="9"/></svg>""")
        }
        for (number in 1..9) files["r/$number.png"] = { MockResponse.Builder().addHeader("Content-Type", "image/png").headersDelay(3, TimeUnit.SECONDS).body(Buffer().write(picture)).build() }
        open { scenario ->
            val pictures = "[...document.querySelector('iframe[src$=\"/1.xhtml\"]')?.contentDocument.querySelectorAll('img, image') ?? []]"
            val missing = "$pictures.filter(one => one.matches('[data-baander-failed]')).length"
            val saidMissing = mutableSetOf<String>()
            compose.waitUntil("all pictures", 40_000) {
                saidMissing += evaluate(scenario, missing)
                evaluate(scenario, "$pictures.filter(one => one.naturalWidth > 0 && !one.matches('[data-baander-waiting]')).length") == "8"
            }
            assertEquals("A picture in line is not missing.", setOf("0"), saidMissing)
            val asked = server.requests.map { it.url.encodedPath }.filter { "/r/" in it }.toSet()
            assertEquals("The one in the drawing too: $asked", 9, asked.size)
        }
    }

    @Test
    fun aLongPressSelectsAWordAndALinkAsks() = open { scenario ->
        compose.waitUntil("the color of the page", 20_000) { shareOf(PAPER) > 0.3f }
        touch { down(Offset(width * 0.3f, height * 0.4f)) }
        Thread.sleep(900)
        touch { up() }
        compose.waitUntil("the bar", 10_000) { isThere("Blue highlight") }
        back(scenario)
        compose.waitUntil("no bar", 10_000) { !isThere("Blue highlight") }

        press("Contents and bookmarks")
        press("Første aften")
        awaitWords("havnens tavle")
        touch { click(Offset(width * 0.3f, height * 0.3f)) }
        compose.await("https://quay.baander.app/tavle")
        compose.onNode(hasText("Cancel") and hasClickAction()).performClick()
    }

    @Test
    fun theSearchAndABookmarkLeadToTheirPlaces() = open {
        press("Contents and bookmarks")
        compose.onNode(hasText("Search") and isSelectable()).performClick()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("intet")
        compose.onNodeWithContentDescription("Search the pages").performClick()
        compose.await("1 find")
        compose.onNode(hasText("Tredje aften, ", substring = true) and hasClickAction()).performClick()
        awaitWords("Her er intet at se.")
        press("Bookmark this page")
        compose.waitUntil("the bookmark", 10_000) { bookmarks.isNotEmpty() }
        // It stands at the word that the search led to, and not at the first one of the page.
        assertEquals("PUT /api/books/fyr/bookmarks/3/${"Her er ".length}", bookmarks.single())
    }

    @Test
    fun aTurnedDeviceKeepsTheWordsInSight() = open { scenario ->
        touch { swipe(Offset(width * 0.8f, centerY), Offset(width * 0.3f, centerY), durationMillis = 120) }
        Thread.sleep(1_500)
        val word = Regex("""\bord\d+\b""").find(compose.onAllNodes(hasText("ord", substring = true)).fetchSemanticsNodes().joinToString { "${it.config}" })!!.value
        scenario.onActivity { it.requestedOrientation = ActivityInfo.SCREEN_ORIENTATION_LANDSCAPE }
        Thread.sleep(3_000)
        awaitWords(word)
        scenario.onActivity { it.requestedOrientation = ActivityInfo.SCREEN_ORIENTATION_PORTRAIT }
        Thread.sleep(3_000)
        awaitWords(word)
        assertEquals("The engine was made once.", 1, server.count("/api/books/files/fyr/r1/2.xhtml"))
    }

    /** It is the first thing on the page, 200 dp wide and high. */
    private fun TouchInjectionScope.enlargeThePicture() {
        val picture = Offset(width * 0.3f, height * 0.25f)
        pinch(picture - Offset(40f, 0f), picture - Offset(200f, 0f), picture + Offset(40f, 0f), picture + Offset(200f, 0f))
    }

    @Test
    fun twoFingersEnlargeAPictureAndTheButtonLeadsBack() {
        files["2.xhtml"] = { page("""<p><img src="r/1.png" width="200" height="200"/></p><p>$LONG</p>""") }
        open { scenario ->
            compose.waitUntil("the color of the page", 20_000) { shareOf(PAPER) > 0.2f }
            touch { enlargeThePicture() }
            compose.waitUntil("the way back", 10_000) { words("Back to the page") }
            assertFalse("The bars stay away.", isThere("Contents and bookmarks"))
            compose.onNode(hasText("Back to the page") and hasClickAction()).performClick()
            compose.waitUntil("the page", 10_000) { !words("Back to the page") }
            // Back does the same, and the book stays open.
            touch { enlargeThePicture() }
            compose.waitUntil("the way back", 10_000) { words("Back to the page") }
            back(scenario)
            compose.waitUntil("the page", 10_000) { !words("Back to the page") }
            assertTrue(place().isNotEmpty())
        }
    }

    /** The files of the other typefaces are there, and the engine sets the text in the one that is chosen. */
    @Test
    fun theTextIsSetInTheTypefaceThatIsChosen() {
        runBlocking { app.core.perform("books.setView", "typeface" to "serif") }
        try {
            open { scenario ->
                compose.waitUntil("the files of the typeface", 20_000) { "Literata Variable" in evaluate(scenario, LOADED_IN_SECTIONS) }
            }
        } finally {
            runBlocking { app.core.perform("books.setView", "typeface" to "printed") }
        }
    }

    private fun answer(request: RecordedRequest): MockResponse? {
        val path = request.url.encodedPath
        return when {
            path == "/api/libraries" -> json("""{"data":[{"publicId":"library-1","name":"Books","type":"book"}]}""")
            path == "/api/user/continue-reading/books" -> json("""{"data":[$ROW],"meta":{"total":1,"last_page":1}}""")
            path == "/api/books" || path == "/api/books/authors" || path == "/api/books/series" -> json("""{"data":[],"meta":{"total":0,"last_page":1}}""")
            path == "/api/books/fyr" -> json("""{"data":$BOOK}""")
            path == "/api/books/fyr/files" -> json("""{"data":{"url":"/api/books/files/fyr/r1/","expiresAt":"2099-01-01T12:00:00+00:00","revision":"r1"}}""")
            path == "/api/books/fyr/marks" -> json("""{"data":[]}""")
            path == "/api/books/fyr/search" ->
                json("""{"data":[{"section":3,"words":[[7,12]],"chapter":"Tredje aften","progress":0.9,"line":[{"text":"Her er ","match":false},{"text":"intet","match":true}]}],"meta":{"total":1,"last_page":1}}""")
            path == "/api/books/other/read" -> json("""{"data":{"progress":null,"readAt":"2026-12-31T18:00:00+00:00"}}""")
            path == "/api/books/fyr/position" -> {
                val body = request.body?.utf8().orEmpty()
                places += body
                json("""{"data":{"progress":0.4,"readAt":null,"updatedAt":"2026-12-31T18:00:00+00:00","place":{"section":2,"character":0}}}""")
            }
            path.startsWith("/api/books/fyr/bookmarks/") -> {
                bookmarks += "${request.method} $path"
                val (section, start) = path.split('/').takeLast(2)
                json("""{"data":{"publicId":"mark-1","kind":"bookmark","section":$section,"start":$start,"end":null,"text":null,"color":null,"note":null,"chapter":"Tredje aften","progress":0.9,
                    "createdAt":"2026-12-31T18:00:00+00:00","updatedAt":"2026-12-31T18:00:00+00:00"}}""")
            }
            path.startsWith("/api/books/files/fyr/r1/") -> fileOf(path.substringAfter("/r1/"))
            else -> null
        }
    }

    private fun fileOf(name: String): MockResponse? = files[name]?.invoke() ?: when (name) {
        "1.xhtml" -> page("""<p><a data-outside="https://quay.baander.app/tavle">$LINK</a></p>""")
        "2.xhtml" -> page("<p>$LONG</p>")
        // What the server would never let through, to try the walls behind it.
        "3.xhtml" -> page("""<p>Her er intet at se.</p><script>document.body.append("Den har " + "kørt")</script><img src="https://outside.baander.app/o.png"/><img src="r/1.png"/>
            <img src="r/7.png" onerror="document.body.append('Den har ' + 'kørt')"/><iframe src="https://outside.baander.app/"/>""",
            head = """<link rel="preconnect" href="https://127.0.0.1:${outside.localPort}/"/>""")
        "s/1.css" -> file("text/css", "body { background: #ffeecc; font-size: 18px } p { margin: 0 }".encodeToByteArray())
        "r/1.png" -> file("image/png", ByteArrayOutputStream().also { Bitmap.createBitmap(8, 8, Bitmap.Config.ARGB_8888).compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray())
        else -> null
    }

    private fun page(body: String, head: String = "") = file(
        "application/xhtml+xml",
        """<?xml version="1.0" encoding="UTF-8"?><html xmlns="http://www.w3.org/1999/xhtml" lang="da"><head><title>Fyrmesteren</title><link rel="stylesheet" href="s/1.css"/>$head</head><body>$body</body></html>"""
            .encodeToByteArray(),
    )

    private fun file(type: String, bytes: ByteArray) = MockResponse.Builder().addHeader("Content-Type", type).body(Buffer().write(bytes)).build()

    private companion object {
        /** The color that the style sheet of the book gives its pages. */
        val PAPER = Color.rgb(0xFF, 0xEE, 0xCC)

        /** The loaded typefaces of the frames that the sections stand in. */
        const val LOADED_IN_SECTIONS = """[...document.querySelectorAll('iframe')].flatMap(frame => [...frame.contentDocument.fonts])
            .filter(face => face.status === 'loaded').map(face => face.family.replaceAll('"', '')).join()"""

        /** A link that fills a page, so that a finger anywhere on it is on the link. */
        val LINK = List(60) { "havnens tavle" }.joinToString(" ")
        val LONG = (1..1500).joinToString(" ") { "ord$it" }
        val FILES = listOf("1.xhtml", "2.xhtml", "3.xhtml", "s/1.css", "r/1.png", "r/7.png").map { "/api/books/files/fyr/r1/$it" }.toSet() + "/api/books/fyr/files"
        const val FACTS = """"publicId":"fyr","title":"Fyrmesteren","authors":["Ghita Nørby"],"series":null,"seriesNumber":null,"year":2019,"publisher":null,"language":"da","coverUrl":null,
            "state":"readable","loved":false,"libraryPublicId":"library-1""""
        const val ROW = """{$FACTS,"reading":{"progress":0.1,"readAt":null,"updatedAt":"2026-12-31T10:00:00+00:00"}}"""
        val BOOK = """{$FACTS,"reading":{"progress":0.1,"readAt":null,"updatedAt":"2026-12-31T10:00:00+00:00","place":{"section":2,"character":0}},"description":null,"rightToLeft":false,
            "revision":"r1","characterCount":${LINK.length + LONG.length + 20},"sections":[{"length":${LINK.length},"linear":true,"size":null,"side":null},{"length":${LONG.length},"linear":true,"size":null,"side":null},
            {"length":20,"linear":true,"size":null,"side":null}],"chapters":[{"title":"Første aften","depth":0,"place":{"section":1,"character":0}},
            {"title":"Anden aften","depth":0,"place":{"section":2,"character":0}},{"title":"Tredje aften","depth":0,"place":{"section":3,"character":0}}],"backMatter":null,"canDownload":false}"""
    }
}
