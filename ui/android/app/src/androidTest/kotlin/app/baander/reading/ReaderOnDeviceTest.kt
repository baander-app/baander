package app.baander.reading

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.text.Spanned
import android.text.style.LocaleSpan
import android.view.KeyEvent
import android.view.accessibility.AccessibilityNodeInfo
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.test.TouchInjectionScope
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.click
import androidx.compose.ui.test.doubleClick
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.pinch
import androidx.compose.ui.test.swipe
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
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import mockwebserver3.RecordedRequest
import okio.Buffer
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotEquals
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeFalse
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

private const val PAGES = 20

/** Fingers on the pages of an issue, with the real client core and a server that draws and remembers them. */
@RunWith(AndroidJUnit4::class)
class ReaderOnDeviceTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    @get:Rule
    val server = TestServer()

    private val app = ApplicationProvider.getApplicationContext<BaanderApplication>()

    /** The bodies of the positions that the server was told. */
    private val positions = CopyOnWriteArrayList<String>()

    /** The bookmarked pages of the issue. */
    private val bookmarks = CopyOnWriteArrayList<Int>()
    private val notes = ConcurrentHashMap<Int, String>()

    /** What was sent of the highlight on page 5, while it is there. */
    @Volatile
    private var highlight: String? = null

    @Before
    fun signIn() {
        assumeFalse("Nobody reads magazines on a TV.", app.isTv)
        assumeTrue("A wide window shows two pages at a time.", app.resources.configuration.screenWidthDp < 900)
        server.respond = ::answer
        app.forgetServer()
        runBlocking {
            app.core.perform("server.set", "address" to server.address)
            app.core.perform("session.login", "email" to "anna@baander.app", "password" to "secret123")
        }
    }

    @After
    fun leaveNothingBehind() = app.forgetServer()

    private fun open(work: (ActivityScenario<MainActivity>) -> Unit) = ActivityScenario.launch(MainActivity::class.java).use { scenario ->
        compose.await("Continue reading")
        compose.onNode(hasText("Harbour Weekly") and hasClickAction()).performClick()
        awaitPages("Page 5 of $PAGES")
        work(scenario)
    }

    private fun pages(shown: String) = compose.onNodeWithContentDescription(shown)
    private fun awaitPages(shown: String) =
        compose.waitUntil(shown, 20_000) { compose.onAllNodes(hasContentDescription(shown)).fetchSemanticsNodes().isNotEmpty() }

    /** A quick one over a third of the window. */
    private fun swipe(shown: Int, toNext: Boolean) = pages("Page $shown of $PAGES").performTouchInput {
        val reach = if (toNext) -width / 3f else width / 3f
        swipe(Offset(centerX - reach / 2, centerY), Offset(centerX + reach / 2, centerY), durationMillis = 120)
    }

    /** Presses a control of the open issue. They go away after three seconds, and a tap in the middle brings them back. */
    private fun press(label: String, shown: String) {
        val control = compose.onAllNodes((hasContentDescription(label) or hasText(label)) and hasClickAction())
        if (control.fetchSemanticsNodes().isEmpty()) pages(shown).performTouchInput { click(center) }
        compose.waitUntil(label, 10_000) { control.fetchSemanticsNodes().isNotEmpty() }
        control.onFirst().performClick()
    }

    private fun back(scenario: ActivityScenario<MainActivity>) = scenario.onActivity { it.onBackPressedDispatcher.onBackPressed() }

    @Test
    fun fingersTurnAndZoomThePagesAndTheServerHearsWhereTheMemberStands() = open { scenario ->
        swipe(5, toNext = true)
        awaitPages("Page 6 of $PAGES")
        swipe(6, toNext = false)
        awaitPages("Page 5 of $PAGES")
        swipe(5, toNext = true)
        awaitPages("Page 6 of $PAGES")

        val zooms = listOf<TouchInjectionScope.() -> Unit>(
            { doubleClick(center) },
            { pinch(center - Offset(40f, 0f), center - Offset(300f, 0f), center + Offset(40f, 0f), center + Offset(300f, 0f)) },
        )
        for (zoom in zooms) {
            server.forgetRequests()
            pages("Page 6 of $PAGES").performTouchInput(zoom)
            compose.waitUntil("a sharper picture", 20_000) { server.requests.any { it.url.encodedPath.endsWith("/pages/6") } }
            // The page is larger than the window now, and moves instead of turning.
            swipe(6, toNext = true)
            compose.waitForIdle()
            pages("Page 6 of $PAGES").assertExists()
            back(scenario)
            compose.waitForIdle()
            swipe(6, toNext = true)
            awaitPages("Page 7 of $PAGES")
            swipe(7, toNext = false)
            awaitPages("Page 6 of $PAGES")
        }

        back(scenario)
        compose.await("Continue reading")
        compose.waitUntil("the position", 10_000) { "\"page\":6" in positions.lastOrNull().orEmpty() }
    }

    @Test
    fun aFoundPageIsNoPositionUntilTheMemberReadsOn() = ActivityScenario.launch(MainActivity::class.java).use { scenario ->
        compose.await("Continue reading")
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("harbour")
        compose.onNodeWithContentDescription("Search the pages").performClick()
        compose.await("2 pages in 1 issue")
        compose.onNode(hasText("Page $PAGES") and hasClickAction()).performClick()
        awaitPages("Page $PAGES of $PAGES")
        Thread.sleep(2_000)
        back(scenario)
        compose.await("2 pages in 1 issue")
        assertEquals("The last page was only looked at.", emptyList<String>(), positions)

        // The list of the open issue is a part of its panel.
        compose.onNode(hasText("Page 12") and hasClickAction()).performClick()
        awaitPages("Page 12 of $PAGES")
        press("Pages and bookmarks", "Page 12 of $PAGES")
        compose.onNode(hasText("Search") and isSelectable()).performClick()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("quay")
        compose.onNodeWithContentDescription("Search the pages").performClick()
        compose.await("1 page")
        compose.onNode(hasText("Page 9") and hasClickAction()).performClick()
        awaitPages("Page 9 of $PAGES")
        Thread.sleep(2_000)
        assertEquals("This one was only looked at, too.", emptyList<String>(), positions)
        swipe(9, toNext = true)
        awaitPages("Page 10 of $PAGES")
        compose.waitUntil("the position", 10_000) { "\"page\":10" in positions.lastOrNull().orEmpty() }
        assertEquals(1, positions.size)
    }

    @Test
    fun aBookmarkAndTheSmallPagesLeadToAPageAndOnePressBack() = open {
        val here = "Page 5 of $PAGES"
        press("Bookmark page 5", here)
        awaitPages("$here, bookmarked")
        compose.waitUntil("the bookmark", 10_000) { bookmarks == listOf(5) }

        press("Pages and bookmarks", "$here, bookmarked")
        compose.waitUntil("small pictures", 20_000) { server.requests.count { it.url.queryParameter("width") == "240" } >= 4 }
        compose.onNodeWithContentDescription("Page 8").performClick()
        awaitPages("Page 8 of $PAGES")
        press("Back to page 5", "Page 8 of $PAGES")
        awaitPages("$here, bookmarked")
        Thread.sleep(2_000)
        assertEquals("The member still stands at page 5.", emptyList<String>(), positions)

        press("Pages and bookmarks", "$here, bookmarked")
        compose.onNode(hasText("Bookmarks") and isSelectable()).performClick()
        compose.await("Bookmark, page 5")
        compose.onNodeWithContentDescription("Close").performClick()
        press("Remove the bookmark of page 5", "$here, bookmarked")
        awaitPages(here)
        compose.waitUntil("no bookmark", 10_000) { bookmarks.isEmpty() }
    }

    private fun isThere(label: String) = compose.onAllNodes(hasContentDescription(label)).fetchSemanticsNodes().isNotEmpty()

    @Test
    fun aRibbonWithWritingOpensItsNoteAndTheBookmarkGoesFromThere() = open {
        val here = "Page 5 of $PAGES"
        press("Bookmark page 5", here)
        compose.waitUntil("the offer", 10_000) { compose.onAllNodes(hasText("Add a note") and hasClickAction()).fetchSemanticsNodes().isNotEmpty() }
        compose.onNode(hasText("Add a note") and hasClickAction()).performClick()
        compose.onNodeWithContentDescription("Note").performTextInput("Show this to Ove")
        compose.onNode(hasText("Save") and hasClickAction()).performClick()
        compose.waitUntil("the note", 10_000) { notes[5] == "Show this to Ove" }

        press("Edit the note of page 5", "$here, bookmarked")
        compose.onNodeWithContentDescription("Note").assertTextContains("Show this to Ove")
        assertEquals("Nothing was removed.", listOf(5), bookmarks)
        compose.onNode(hasText("Remove the bookmark") and hasClickAction()).performClick()
        awaitPages(here)
        compose.waitUntil("no bookmark", 10_000) { bookmarks.isEmpty() }
    }

    @Test
    fun theWordsOfAPageAreReadInItsPlaceAndBackLeadsToThePage() = open { scenario ->
        val here = "Page 5 of $PAGES"
        press("View", here)
        compose.onNode(hasText("Read as text") and hasClickAction()).performClick()
        // The sheet has a window of its own, which gets the key.
        instrumentation.sendKeyDownUpSync(KeyEvent.KEYCODE_BACK)
        compose.waitUntil("the words", 20_000) { compose.onAllNodes(hasText("harbour")).fetchSemanticsNodes().isNotEmpty() }
        compose.onNodeWithText("Page 5").assertExists()
        back(scenario)
        compose.waitUntil("the page", 10_000) { compose.onAllNodes(hasText("harbour")).fetchSemanticsNodes().isEmpty() }
        pages(here).assertExists()
    }

    private val instrumentation = InstrumentationRegistry.getInstrumentation()

    private fun AccessibilityNodeInfo.below(): Sequence<AccessibilityNodeInfo> = sequenceOf(this) + (0..<childCount).asSequence().mapNotNull(::getChild).flatMap { it.below() }

    @Test
    fun aScreenReaderGetsTheWordsOfAPageWithTheirLanguage() = open {
        fun words() = instrumentation.uiAutomation.rootInActiveWindow?.below()?.map { it.text }?.firstOrNull { it != null && "harbour library" in it }
        compose.waitUntil("the words", 20_000) { words() != null }
        val languages = (words() as Spanned).run { getSpans(0, length, LocaleSpan::class.java) }.map { it.locale?.toLanguageTag() }
        assertEquals(listOf("da"), languages)
    }

    @Test
    fun escapeClosesThePanelAndARingSaysThatTheKeysBelongToThePages() = open {
        fun press(key: Int) = instrumentation.sendKeyDownUpSync(key).also { compose.waitForIdle() }
        fun hasPanel() = compose.onAllNodes(hasText("Bookmarks") and isSelectable()).fetchSemanticsNodes().isNotEmpty()
        // The ring is 2 dp wide, within an edge of 2 dp.
        fun atTheEdge(): Int {
            val at = 3 * app.resources.displayMetrics.density
            return instrumentation.uiAutomation.takeScreenshot().run { copy(Bitmap.Config.ARGB_8888, false).getPixel(at.toInt(), height / 2) }
        }
        fun awaitThePage() = compose.waitUntil("the white page", 20_000) { atTheEdge() == Color.WHITE }
        awaitThePage()
        press(KeyEvent.KEYCODE_O)
        compose.waitUntil("the panel", 10_000) { hasPanel() }
        press(KeyEvent.KEYCODE_ESCAPE)
        compose.waitUntil("no panel", 10_000) { !hasPanel() }
        Thread.sleep(500)
        assertNotEquals(Color.WHITE, atTheEdge())
        press(KeyEvent.KEYCODE_DPAD_RIGHT)
        awaitPages("Page 6 of $PAGES")
        awaitThePage()
    }

    @Test
    fun theTwoPagesOfAPairStandBesideEachOtherInTheOverviewToo() = open {
        runBlocking { app.core.perform("reading.setView", "layout" to "two") }
        try {
            awaitPages("Pages 4 and 5 of $PAGES")
            press("Pages and bookmarks", "Pages 4 and 5 of $PAGES")
            fun tile(page: Int) = compose.onNode(hasContentDescription("Page $page") and hasClickAction()).fetchSemanticsNode().boundsInRoot
            compose.waitUntil("the overview", 10_000) { compose.onAllNodes(hasContentDescription("Page 4") and hasClickAction()).fetchSemanticsNodes().isNotEmpty() }
            assertEquals(tile(4).top, tile(5).top)
            assertTrue(tile(4).right <= tile(5).left)
            compose.onNode(hasScrollToIndexAction()).performScrollToIndex(0)
            assertEquals("Nothing stands beside the cover.", tile(3).left, tile(1).left)
        } finally {
            runBlocking { app.core.perform("reading.setView", "layout" to "automatic") }
        }
    }

    /** The middle of the word "harbour" on a page that fits the window. */
    private fun TouchInjectionScope.onTheWord(): Offset {
        val page = Size(minOf(width.toFloat(), height * 210f / 297), minOf(height.toFloat(), width * 297f / 210))
        return center + Offset(page.width * (0.35f - 0.5f), page.height * (0.6f - 0.5f))
    }

    @Test
    fun aLongPressSelectsAWordThatAColorHighlights() = open {
        val here = "Page 5 of $PAGES"
        compose.waitUntil("the words", 20_000) { server.requests.any { it.url.encodedPath.endsWith("/pages/5/words") } }
        // The core knows them a moment later. It measures how long the finger rests, so the time between the two has to pass.
        for (attempt in 1..5) {
            pages(here).performTouchInput { down(onTheWord()) }
            Thread.sleep(800)
            pages(here).performTouchInput { up() }
            Thread.sleep(500)
            if (isThere("Copy")) break
        }
        compose.waitUntil("the bar", 10_000) { isThere("Green highlight") }
        compose.onNodeWithContentDescription("Green highlight").performClick()
        compose.waitUntil("the highlight", 10_000) { highlight != null }
        assertTrue(highlight, "\"text\":\"harbour\"" in highlight!! && "\"color\":\"green\"" in highlight!!)
        compose.waitUntil("its name", 10_000) { isThere("Green highlight, page 5, harbour") }

        pages(here).performTouchInput { click(onTheWord()) }
        compose.waitUntil("the bar", 10_000) { isThere("Remove the highlight") }
        compose.onNodeWithContentDescription("Remove the highlight").performClick()
        compose.waitUntil("no highlight", 10_000) { highlight == null }
        compose.await("The highlight on page 5 was removed")
    }

    /** The page that a screen reader hears of. */
    private fun shownPage() = (1..PAGES).first { isThere("Page $it of $PAGES") }

    @Test
    fun pagesThatScrollGoOnWithAThrowAndTheServerHearsWhereTheyStop() {
        runBlocking { app.core.perform("reading.setView", "layout" to "scroll") }
        try {
            open { scenario ->
                pages("Page 5 of $PAGES").performTouchInput { swipe(center + Offset(0f, height / 6f), center - Offset(0f, height / 6f), durationMillis = 90) }
                // The finger alone goes a third of the window, which is less than a page.
                compose.waitUntil("a page further on", 10_000) { shownPage() >= 7 }
                Thread.sleep(3_000)
                val reached = shownPage()
                // A finger at the edge turns no page here, and one in the middle brings the controls.
                pages("Page $reached of $PAGES").performTouchInput { click(center) }
                compose.waitUntil("the controls", 10_000) { isThere("View") }
                back(scenario)
                compose.await("Continue reading")
                compose.waitUntil("the position", 10_000) { "\"page\":$reached" in positions.lastOrNull().orEmpty() }
            }
        } finally {
            runBlocking { app.core.perform("reading.setView", "layout" to "automatic") }
        }
    }

    private fun answer(request: RecordedRequest): MockResponse? {
        val path = request.url.encodedPath
        return when {
            path == "/api/libraries" -> json("""{"data":[{"publicId":"library-1","name":"Magazines","type":"publication"}]}""")
            path == "/api/user/continue-reading" -> json("""{"data":[$ISSUE],"meta":{"total":1,"last_page":1}}""")
            path == "/api/reading/publications" -> json("""{"data":[],"meta":{"total":0,"last_page":1}}""")
            path == "/api/reading/search" ->
                json("""{"data":{"total":2,"issues":[{"issue":$ISSUE,"pages":[{"page":12,"line":[{"text":"the ","match":false},{"text":"harbour","match":true}]},
                    {"page":$PAGES,"line":[{"text":"Harbour","match":true}]}]}]}}""")
            path == "/api/reading/issues/issue-1/search" -> json("""{"data":{"total":1,"pages":[{"page":9,"line":[{"text":"quay","match":true}]}]}}""")
            path == "/api/reading/issues/issue-1" -> json("""{"data":$ISSUE}""")
            path == "/api/reading/issues/issue-1/position" -> {
                val body = request.body?.utf8().orEmpty()
                positions += body
                json("""{"data":{"page":6,"readAt":null,"updatedAt":"2026-12-29T18:00:00+00:00"}}""")
            }
            path == "/api/reading/issues/issue-1/marks" -> json("""{"data":[${(bookmarks.sorted().map { mark(it) } + listOfNotNull(highlight?.let { green() })).joinToString()}]}""")
            path == "/api/reading/issues/issue-1/highlights" -> {
                highlight = request.body?.utf8()
                json("""{"data":${green()}}""", 201)
            }
            path == "/api/reading/marks/highlight-1" -> MockResponse(code = 204).also { highlight = null }
            path.endsWith("/words") ->
                json("""{"data":{"page":5,"matches":0,"words":[{"text":"harbour","box":[3000,5900,4000,6100],"line":0,"block":0,"continues":false,"match":null}]}}""")
            path.startsWith("/api/reading/issues/issue-1/bookmarks/") -> {
                val page = path.substringAfterLast('/').toInt()
                bookmarks -= page
                notes -= page
                if (request.method == "DELETE") return MockResponse(code = 204)
                bookmarks += page
                Regex(""""note":"([^"]+)"""").find(request.body?.utf8().orEmpty())?.let { notes[page] = it.groupValues[1] }
                json("""{"data":${mark(page)}}""")
            }
            path.endsWith("/text") -> json("""{"data":{"page":1,"text":"The harbour library opens its reading room again."}}""")
            path.startsWith("/api/reading/issues/issue-1/pages/") ->
                MockResponse.Builder().addHeader("Content-Type", "image/jpeg").body(Buffer().write(drawn(request.url.queryParameter("width")!!.toInt()))).build()
            else -> null
        }
    }

    private fun mark(page: Int) =
        """{"publicId":"mark-$page","kind":"bookmark","page":$page,"note":${notes[page]?.let { "\"$it\"" } ?: "null"},"text":null,"color":null,"lines":null,"createdAt":"2026-12-30T20:00:00+00:00","updatedAt":"2026-12-30T20:00:00+00:00"}"""

    private fun green() = """{"publicId":"highlight-1","kind":"highlight","page":5,"note":null,"text":"harbour","color":"green","lines":[[3000,5900,4000,6100]],
        "createdAt":"2026-12-31T10:00:00+00:00","updatedAt":"2026-12-31T10:00:00+00:00"}"""

    private fun drawn(width: Int): ByteArray {
        val picture = Bitmap.createBitmap(width, width * 297 / 210, Bitmap.Config.ARGB_8888)
        Canvas(picture).drawColor(Color.WHITE)
        return ByteArrayOutputStream().also { picture.compress(Bitmap.CompressFormat.JPEG, 80, it) }.toByteArray()
    }

    private companion object {
        val ISSUE = """{"publicId":"issue-1","publication":{"publicId":"harbour","title":"Harbour Weekly","language":"da"},
            "designation":{"date":"2026-12-31","week":null,"number":53,"year":2026},"pageCount":$PAGES,"coverUrl":null,"state":"readable",
            "reading":{"page":5,"readAt":null,"updatedAt":"2026-12-29T10:00:00+00:00"},"libraryPublicId":"library-1",
            "previous":null,"next":null,"pageSizes":[${(1..PAGES).joinToString { "[595,842]" }}],"hasText":true,"canDownload":false}"""
    }
}
