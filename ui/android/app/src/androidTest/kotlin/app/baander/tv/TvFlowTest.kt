package app.baander.tv

import android.os.SystemClock
import android.view.KeyEvent
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isFocused
import androidx.compose.ui.test.junit4.v2.createEmptyComposeRule
import androidx.test.core.app.ActivityScenario
import androidx.test.core.app.ApplicationProvider
import androidx.test.ext.junit.runners.AndroidJUnit4
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.BaanderApplication
import app.baander.MainActivity
import app.baander.await
import app.baander.forgetServer
import app.baander.platform.TestServer
import app.baander.platform.json
import app.baander.platform.liveMessage
import mockwebserver3.MockResponse
import mockwebserver3.RecordedRequest
import okhttp3.WebSocket
import okhttp3.WebSocketListener
import org.junit.After
import org.junit.Assert.assertEquals
import org.junit.Assume.assumeTrue
import org.junit.Before
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith

/** The app on a TV with the real client core and Android's own keys, against the server inside the test. */
@RunWith(AndroidJUnit4::class)
class TvFlowTest {
    @get:Rule
    val compose = createEmptyComposeRule()

    @get:Rule
    val server = TestServer()

    private val app = ApplicationProvider.getApplicationContext<BaanderApplication>()
    private val keys = InstrumentationRegistry.getInstrumentation()
    private var codes = 0

    @Volatile
    private var approves = false

    /** How often the TV has said that it plays nothing more. */
    @Volatile
    private var closes = 0
    private var closesBefore = 0

    @Before
    fun beginLikeANewApp() {
        assumeTrue("Only a TV has these pages.", app.isTv)
        app.forgetServer()
        // Tests begin as if somebody touched the screen.
        keys.setInTouchMode(false)
        server.respond = ::answer
    }

    @After
    fun leaveNothingBehind() {
        if (app.isTv) app.forgetServer()
    }

    private fun answer(request: RecordedRequest): MockResponse? = when (request.url.encodedPath) {
        // The first code is worth nothing after three seconds.
        "/api/oauth/device/authorize" -> json(
            """{"device_code":"device-${++codes}","user_code":"${if (codes == 1) "BCDF-GHJK" else "LMNP-QRST"}","verification_uri":"https://music.baander.app/device",
                "verification_uri_complete":"https://music.baander.app/device?user_code=X","expires_in":${if (codes == 1) 3 else 900},"interval":1}""",
        )
        "/api/oauth/token" ->
            if (approves) json("""{"access_token":"access","refresh_token":"refresh","expires_in":2592000,"token_type":"DPoP"}""")
            else json("""{"error":"authorization_pending"}""", 400)
        "/api/oauth/revoke" -> json("{}")
        "/api/session/close" -> json("{}").also { closes++ }
        "/api/libraries" -> json("""{"data":[{"publicId":"library-1","name":"Music","type":"music"}]}""")
        "/api/albums/", "/api/albums" ->
            json("""{"data":[{"publicId":"album-1","title":"Glass Harbour","artistName":"Lily Broberg"}],"meta":{"last_page":1,"total":1}}""")
        "/api/ws" -> MockResponse.Builder().webSocketUpgrade(PlaybackSession()).build()
        else -> null
    }

    /** What the server says of playback to a TV on which nothing plays. The change to another member waits for it. */
    private class PlaybackSession : WebSocketListener() {
        private var revision = 0

        override fun onMessage(webSocket: WebSocket, text: String) {
            when {
                "live.subscribe" in text -> webSocket.send(liveMessage("ready", "catalog"))
                "\"session.endpoint\"" in text ->
                    webSocket.send(snapshot(""""endpoint":{"destinationId":"device","incarnationId":"tv-$revision","epoch":1,"capability":"secret"}"""))
                "\"action\":\"stop\"" in text -> {
                    val request = checkNotNull(Regex(""""requestId":"([^"]+)"""").find(text)).groupValues[1]
                    webSocket.send(snapshot(""""requestResult":{"requestId":"$request","outcome":"retained"}"""))
                }
            }
        }

        override fun onClosing(webSocket: WebSocket, code: Int, reason: String) {
            webSocket.close(code, null)
        }

        private fun snapshot(more: String) =
            """{"type":"session.snapshot","data":{"schemaVersion":1,"publicId":"session","revision":${++revision},"media":null,"queue":[],
                "currentTrackIndex":0,"position":0,"desiredState":"stopped","observedState":"stopped","activeIncarnationId":null,
                "transfer":null,"destinations":[],"commands":[],$more}}"""
    }

    private fun press(code: Int, times: Int = 1) = repeat(times) { keys.sendKeyDownUpSync(code) }
    private fun ok() = press(KeyEvent.KEYCODE_DPAD_CENTER)

    /** Exactly one element has the focus, and it is this one. */
    private fun awaitFocus(text: String) = compose.waitUntil("\"$text\" has the focus", 20_000) {
        compose.onAllNodes(isFocused()).fetchSemanticsNodes(atLeastOneRootRequired = false).size == 1 &&
            compose.onAllNodes(isFocused() and hasText(text, substring = true)).fetchSemanticsNodes(atLeastOneRootRequired = false).size == 1
    }

    @Test
    fun aMemberSignsInWithTheSecondCodeAndIsAskedForTheirPinAfterwards() {
        ActivityScenario.launch(MainActivity::class.java).use { page ->
            compose.await("Your servers")
            awaitFocus("a")
            // The keys of a real keyboard work as well.
            keys.sendStringSync(server.address)
            compose.await(server.address)
            press(KeyEvent.KEYCODE_DPAD_DOWN, times = 5)
            awaitFocus("Connect")
            ok()
            compose.await("BCDF-GHJK")
            awaitFocus("Cancel")

            compose.await("LMNP-QRST")
            approves = true
            awaitFocus("Anna Sørensen")
            ok()
            awaitFocus("Glass Harbour")

            // The only member has nothing to choose after standby, until they have a PIN.
            switchOffAndOn(page)
            awaitFocus("Glass Harbour")

            press(KeyEvent.KEYCODE_DPAD_LEFT)
            awaitFocus("Music")
            // Radio, Search and Now playing are between Music and Who's listening.
            press(KeyEvent.KEYCODE_DPAD_DOWN, times = 5)
            awaitFocus("Settings")
            ok()
            awaitFocus("Your PIN")
            ok()
            enterPin(digits = 4)
            awaitFocus("On")

            switchOffAndOn(page)
            awaitFocus("Anna Sørensen")
            ok()
            awaitFocus("1")
            enterPin(digits = 5)
            compose.await("That PIN is incorrect. 4 attempts left.")
            press(KeyEvent.KEYCODE_DPAD_UP, times = 4)
            awaitFocus("3")
            press(KeyEvent.KEYCODE_DPAD_LEFT, times = 2)
            enterPin(digits = 4)
            awaitFocus("Glass Harbour")
            assertEquals("the sign-ins that the TV has begun, the expired one among them", 2, codes)
        }
    }

    /** Until its window has the focus again the page looks as before standby, and keys do not reach it. */
    private fun switchOffAndOn(page: ActivityScenario<MainActivity>) {
        keys.uiAutomation.executeShellCommand("input keyevent KEYCODE_SLEEP").close()
        await("the server hears that playback has ended") { closes > closesBefore }
        closesBefore = closes
        keys.uiAutomation.executeShellCommand("input keyevent KEYCODE_WAKEUP").close()
        await("the page has the keys again") {
            var hasFocus = false
            page.onActivity { hasFocus = it.hasWindowFocus() }
            hasFocus
        }
    }

    private fun await(what: String, holds: () -> Boolean) {
        val end = SystemClock.uptimeMillis() + 20_000
        while (!holds()) {
            check(SystemClock.uptimeMillis() < end) { "Waited in vain until $what." }
            SystemClock.sleep(50)
        }
    }

    private fun enterPin(digits: Int) {
        awaitFocus("1")
        repeat(digits) { ok() }
        press(KeyEvent.KEYCODE_DPAD_DOWN, times = 4)
        awaitFocus("Continue")
        ok()
    }
}
