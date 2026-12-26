package app.baander.diagnostics

import android.Manifest
import android.content.Context
import android.os.Build
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTextInput
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.platform.TestServer
import app.baander.platform.json
import java.io.File
import mockwebserver3.MockResponse
import okio.Buffer
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class DiagnosticsTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    @get:Rule
    val server = TestServer()

    private val context = ApplicationProvider.getApplicationContext<Context>()

    @Before
    fun beginAnew() {
        File(context.noBackupFilesDir, "diagnostics").deleteRecursively()
        // Android's question would cover the page.
        if (Build.VERSION.SDK_INT >= 37) {
            InstrumentationRegistry.getInstrumentation().uiAutomation
                .grantRuntimePermission(context.packageName, Manifest.permission.ACCESS_LOCAL_NETWORK)
        }
    }

    private fun await(text: String) = compose.waitUntil(timeoutMillis = 60_000) {
        compose.onAllNodes(hasText(text, substring = true)).fetchSemanticsNodes().isNotEmpty()
    }

    @Test
    fun aPersonSignsInAndMeasuresTheDevice() {
        server.respond = { request ->
            val path = request.url.encodedPath.removeSuffix("/")
            when {
                path == "/api/albums" ->
                    json("""{"data":[${List(50) { """{"coverImage":{"url":"/api/albums/$it/cover"}}""" }.joinToString()}],"meta":{"last_page":1,"total":50}}""")
                path.startsWith("/api/albums/") ->
                    MockResponse.Builder().addHeader("Content-Type", "image/webp").body(Buffer().write(ByteArray(60_000))).build()
                else -> null
            }
        }
        ActivityScenario.launch(DiagnosticsActivity::class.java).use {
            await("Sign in")
            listOf(server.address, "anna@baander.app", "secret123").forEachIndexed { index, text ->
                compose.onAllNodes(hasSetTextAction())[index].performTextInput(text)
            }
            compose.onNodeWithText("Sign in").performScrollTo().performClick()
            await("Live connection: current")

            compose.onNodeWithText("Measure").performScrollTo().performClick()
            await("Signatures in ")
            await("50 covers in ")

            compose.onNodeWithText("Sign out").performScrollTo().performClick()
            await("Sign in")
        }
    }
}
