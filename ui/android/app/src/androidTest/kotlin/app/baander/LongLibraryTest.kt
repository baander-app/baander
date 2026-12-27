package app.baander

import android.content.pm.PackageManager
import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.os.Debug
import android.util.Log
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.createEmptyComposeRule
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToIndex
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import app.baander.core.perform
import app.baander.platform.TestServer
import app.baander.platform.json
import kotlinx.coroutines.runBlocking
import mockwebserver3.MockResponse
import mockwebserver3.RecordedRequest
import okio.Buffer
import org.junit.After
import org.junit.Assert.assertTrue
import org.junit.Assume.assumeFalse
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import java.io.ByteArrayOutputStream

private const val SONGS = 10_000

/** The songs of a large library with the real client core, each with a cover of its own. */
@RunWith(AndroidJUnit4::class)
class LongLibraryTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    @get:Rule
    val server = TestServer()

    private val app = ApplicationProvider.getApplicationContext<BaanderApplication>()
    private val cover = coverPicture()

    @Before
    fun signIn() {
        assumeFalse("The pages for a TV do not exist yet.", app.packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK))
        server.respond = ::answer
        app.forgetServer()
        runBlocking {
            app.core.perform("server.set", "address" to server.address)
            app.core.perform("session.login", "email" to "anna@baander.app", "password" to "secret123")
        }
    }

    @After
    fun leaveNothingBehind() = app.forgetServer()

    @Test
    fun tenThousandSongsScrollToTheirEndInAboutTheMemoryOfTheFirstOnes() {
        ActivityScenario.launch(MainActivity::class.java).use {
            compose.await("Songs")
            compose.onNode(hasText("Songs") and hasClickAction()).performScrollTo().performClick()
            compose.await("Song 00000")
            val list = compose.onNode(hasScrollToIndexAction())
            // The first few thousand fill what the pictures may take, and warm up everything else.
            val held = (0 until SONGS step 2_000).map { first ->
                for (index in first until first + 2_000 step 20) list.performScrollToIndex(index)
                compose.await("Song %05d".format(first + 1_980))
                memory()
            }
            list.performScrollToIndex(SONGS - 1)
            compose.await("Song 09999")
            Log.i("Baander", "10,000 songs: $held MB after each 2,000")
            assertTrue("$held MB", held.last() - held[1] < 8)
        }
    }

    /** What Kotlin and native code hold, in MB. */
    private fun memory(): Long {
        compose.waitForIdle()
        server.forgetRequests()
        repeat(3) {
            Runtime.getRuntime().gc()
            Runtime.getRuntime().runFinalization()
            Thread.sleep(200)
        }
        val kotlin = Runtime.getRuntime().run { totalMemory() - freeMemory() }
        return (kotlin + Debug.getNativeHeapAllocatedSize()) / (1024 * 1024)
    }

    private fun answer(request: RecordedRequest): MockResponse? = when {
        request.url.encodedPath == "/api/libraries" -> json("""{"data":[{"publicId":"library-1","name":"Music","type":"music"}]}""")
        request.url.encodedPath == "/api/songs/" -> songs(request.url.queryParameter("cursor")?.toInt() ?: 0)
        request.url.encodedPath.startsWith("/api/albums/") && request.url.encodedPath.endsWith("/cover") ->
            MockResponse.Builder().addHeader("Content-Type", "image/png").body(Buffer().write(cover)).build()
        else -> null
    }

    private fun songs(first: Int): MockResponse {
        val rows = (first until minOf(first + 100, SONGS)).joinToString { index ->
            val number = "%05d".format(index)
            """{"publicId":"song-$number","albumId":"album-$number","available":true,"title":"Song $number","artistName":"Somebody","albumName":"Album $number",
                "length":200.5,"track":1,"bitrate":900000}"""
        }
        val next = if (first + 100 < SONGS) "\"${first + 100}\"" else "null"
        return json("""{"data":[$rows],"meta":{"total":$SONGS,"next_cursor":$next,"has_next_page":${first + 100 < SONGS}}}""")
    }

    private fun coverPicture(): ByteArray {
        val picture = Bitmap.createBitmap(300, 300, Bitmap.Config.ARGB_8888)
        Canvas(picture).drawColor(Color.rgb(31, 138, 155))
        return ByteArrayOutputStream().also { picture.compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray()
    }
}
