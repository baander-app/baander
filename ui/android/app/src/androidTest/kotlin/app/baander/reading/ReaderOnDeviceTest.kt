package app.baander.reading

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.test.TouchInjectionScope
import androidx.compose.ui.test.doubleClick
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.pinch
import androidx.compose.ui.test.swipe
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.BaanderApplication
import app.baander.MainActivity
import app.baander.await
import app.baander.core.perform
import app.baander.forgetServer
import app.baander.platform.TestServer
import app.baander.platform.json
import java.io.ByteArrayOutputStream
import java.util.concurrent.CopyOnWriteArrayList
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import mockwebserver3.RecordedRequest
import okio.Buffer
import org.junit.After
import org.junit.Assert.assertEquals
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

        // The list of the open issue comes with the button in its bar.
        compose.onNode(hasText("Page 12") and hasClickAction()).performClick()
        awaitPages("Page 12 of $PAGES")
        compose.onNodeWithContentDescription("Search this issue").performClick()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("quay")
        compose.onNodeWithContentDescription("Search the pages").performClick()
        compose.await("1 page")
        compose.onNode(hasText("Page 9") and hasClickAction()).performClick()
        awaitPages("Page 9 of $PAGES")
        compose.waitUntil("the position", 10_000) { "\"page\":9" in positions.lastOrNull().orEmpty() }
        assertEquals(1, positions.size)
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
            path.endsWith("/text") -> json("""{"data":{"page":1,"text":"The harbour library opens its reading room again."}}""")
            path.startsWith("/api/reading/issues/issue-1/pages/") ->
                MockResponse.Builder().addHeader("Content-Type", "image/jpeg").body(Buffer().write(drawn(request.url.queryParameter("width")!!.toInt()))).build()
            else -> null
        }
    }

    private fun drawn(width: Int): ByteArray {
        val picture = Bitmap.createBitmap(width, width * 297 / 210, Bitmap.Config.ARGB_8888)
        Canvas(picture).drawColor(Color.WHITE)
        return ByteArrayOutputStream().also { picture.compress(Bitmap.CompressFormat.JPEG, 80, it) }.toByteArray()
    }

    private companion object {
        val ISSUE = """{"publicId":"issue-1","publication":{"publicId":"harbour","title":"Harbour Weekly"},
            "designation":{"date":"2026-12-31","week":null,"number":53,"year":2026},"pageCount":$PAGES,"coverUrl":null,"state":"readable",
            "reading":{"page":5,"readAt":null,"updatedAt":"2026-12-29T10:00:00+00:00"},"libraryPublicId":"library-1",
            "pageSizes":[${(1..PAGES).joinToString { "[595,842]" }}],"hasText":true,"canDownload":false}"""
    }
}
