package app.baander.tv

import android.content.pm.PackageManager
import android.os.SystemClock
import android.view.KeyEvent
import android.view.inspector.WindowInspector
import androidx.activity.ComponentActivity
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.isFocused
import androidx.compose.ui.test.isRoot
import androidx.compose.ui.test.junit4.AndroidComposeTestRule
import androidx.test.ext.junit.rules.ActivityScenarioRule
import androidx.test.platform.app.InstrumentationRegistry
import app.baander.PUBLIC_SERVER
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.search.answerSearches
import kotlinx.serialization.json.JsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.rules.ExternalResource
import org.robolectric.RuntimeEnvironment
import org.robolectric.Shadows.shadowOf
import org.robolectric.util.ReflectionHelpers
import org.robolectric.util.ReflectionHelpers.ClassParameter

typealias TvRule = AndroidComposeTestRule<ActivityScenarioRule<ComponentActivity>, ComponentActivity>

/** A member as the client core tells of them. */
fun member(name: String, asks: String = "nothing", isActive: Boolean = false, hasPin: Boolean = asks == "pin", lockedFor: Int = 0) =
    """{"id":"${name.lowercase()}","account":"user_${name.lowercase()}","name":"$name","avatar":"","active":$isActive,"hasPin":$hasPin,"lockedForSeconds":$lockedFor,"asks":"$asks"}"""

fun household(vararg members: String, server: String = PUBLIC_SERVER, pins: Boolean = true) = """{"server":"$server","pins":$pins,"members":[${members.joinToString()}]}"""

/** Makes this device a TV, before its window is there. */
class TvDevice : ExternalResource() {
    override fun before() {
        shadowOf(RuntimeEnvironment.getApplication().packageManager).setSystemFeature(PackageManager.FEATURE_LEANBACK, true)
        InstrumentationRegistry.getInstrumentation().setInTouchMode(false)
    }
}

/** A TV on a fake client core, where a choice of a member is their turn. */
fun tvOf(vararg members: String, server: String = PUBLIC_SERVER): TestApp =
    TestApp().also(SampleLibrary::into).also(SampleLibrary::answerSearches).apply {
        core.show("members", household(*members, server = server))
        core.show("together", """{"members":[],"starter":"","playing":false,"denied":[],"warning":""}""")
        core.show("live", """{"status":"current"}""")
        core.show("members.send", "{}")
        core.show("playback.position", """{"position":0}""")
        core.show("queue", """{"tracks":[],"index":0}""")
        core.show("playback", """{"kind":"","message":""}""")
        core.show("playback.unavailableSettings", """{"settings":["crossfade"]}""")
        core.answer("members.choose") { asked ->
            val chosen = (asked["member"] as JsonPrimitive).content
            core.show("members", household(*members.map { it.replace("\"active\":true", "\"active\":false").replace(Regex("(\"id\":\"$chosen\".*)\"active\":false"), "$1\"active\":true") }.toTypedArray()))
            "null"
        }
    }

/** What a remote can do, and nothing else. */
class Remote(private val compose: TvRule) {
    private fun press(vararg codes: Int) {
        for (code in codes) {
            for (action in listOf(KeyEvent.ACTION_DOWN, KeyEvent.ACTION_UP)) compose.runOnIdle { window.dispatchKeyEvent(KeyEvent(action, code)) }
            compose.waitForIdle()
        }
    }

    /** Long enough for Android to repeat the key. */
    fun holdOk() {
        val now = SystemClock.uptimeMillis()
        for (repeat in 0..2) {
            compose.runOnIdle { window.dispatchKeyEvent(KeyEvent(now, now + 500L * repeat, KeyEvent.ACTION_DOWN, KeyEvent.KEYCODE_DPAD_CENTER, repeat)) }
            compose.waitForIdle()
        }
        compose.runOnIdle { window.dispatchKeyEvent(KeyEvent(KeyEvent.ACTION_UP, KeyEvent.KEYCODE_DPAD_CENTER)) }
        compose.waitForIdle()
    }

    /** Without waiting for what follows from it. */
    fun pressAtOnce(code: Int) = compose.runOnUiThread {
        for (action in listOf(KeyEvent.ACTION_DOWN, KeyEvent.ACTION_UP)) window.dispatchKeyEvent(KeyEvent(action, code))
    }

    /** That of the page, or of what lies over it. */
    private val window get() = WindowInspector.getGlobalWindowViews().last()

    fun left() = press(KeyEvent.KEYCODE_DPAD_LEFT)
    fun right() = press(KeyEvent.KEYCODE_DPAD_RIGHT)
    fun up() = press(KeyEvent.KEYCODE_DPAD_UP)
    fun down() = press(KeyEvent.KEYCODE_DPAD_DOWN)
    fun ok() = press(KeyEvent.KEYCODE_DPAD_CENTER)
    fun menu() = press(KeyEvent.KEYCODE_MENU)

    /** Android gives this key to the window's own handlers. */
    fun back() {
        compose.runOnIdle { compose.activity.onBackPressedDispatcher.onBackPressed() }
        compose.waitForIdle()
    }
    fun playPause() = press(KeyEvent.KEYCODE_MEDIA_PLAY_PAUSE)

    /** Robolectric gives no window the focus, and only one that has it shows the ring. */
    fun giveFocusToTopWindow() = compose.runOnIdle {
        val windows = WindowInspector.getGlobalWindowViews()
        for (each in windows) {
            val hasFocus = ClassParameter.from(Boolean::class.javaPrimitiveType, each == windows.last())
            ReflectionHelpers.callInstanceMethod<Unit>(each.viewTreeObserver, "dispatchOnWindowFocusChange", hasFocus)
        }
    }

    /** Those of the window on top. The page under a question keeps its own for later and does not show it. */
    private fun nodes(): List<SemanticsNode> {
        val top = compose.onAllNodes(isRoot()).fetchSemanticsNodes().last()
        return compose.onAllNodes(isFocused()).fetchSemanticsNodes().filter { it.root == top.root }
    }

    /** The text of the one element that has the focus. A second one or none is a failure. */
    val focused: String
        get() {
            compose.waitForIdle()
            val nodes = nodes()
            assertEquals("elements with the focus: ${nodes.map(::textOf)}", 1, nodes.size)
            return textOf(nodes.single())
        }

    /** From any page beside the rail to that of an entry of it. */
    fun go(entry: Entry) {
        while (!isOnRail) left()
        repeat(Entry.entries.size) { up() }
        while (focused != compose.activity.getString(entry.title)) down()
        ok()
    }

    /** From the first row of a start page to one of the ways above it. */
    fun goUpTo(section: String) {
        up()
        repeat(6) { left() }
        if (isOnRail) right()
        repeat(6) { if (!focused.startsWith(section)) if (bounds.top < 200) right() }
        ok()
    }

    val isOnRail get() = bounds.right <= 200 * compose.density.density

    /** Where that element is, in pixels. */
    val bounds: Rect
        get() = nodes().single().boundsInRoot

    fun awaitFocus(text: String) = try {
        compose.waitUntil(text, 10_000) { nodes().singleOrNull()?.let(::textOf).orEmpty().startsWith(text) }
    } catch (failure: androidx.compose.ui.test.ComposeTimeoutException) {
        throw AssertionError("$text should have the focus, and $focused has it", failure)
    }

    private fun textOf(node: SemanticsNode): String =
        (node.config.getOrNull(SemanticsProperties.Text).orEmpty().map { it.text } + node.config.getOrNull(SemanticsProperties.ContentDescription).orEmpty()).joinToString(" | ")
}
