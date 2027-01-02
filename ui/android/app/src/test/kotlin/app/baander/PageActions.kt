package app.baander

import android.app.Activity
import android.content.Context
import android.graphics.Insets
import android.os.Looper
import android.text.Spanned
import android.text.style.LocaleSpan
import android.view.KeyEvent
import android.view.View
import android.view.ViewGroup
import android.view.WindowInsets
import android.view.accessibility.AccessibilityManager
import android.view.inspector.WindowInspector
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.platform.ViewRootForTest
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsNode
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.SemanticsNodeInteraction
import androidx.compose.ui.test.TouchInjectionScope
import androidx.compose.ui.test.hasAnyChild
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.unit.dp
import app.baander.library.Covers
import kotlin.math.roundToInt
import org.robolectric.Shadows.shadowOf

/** What the tests do with the pages of the library, as a person does it. */
private fun named(label: String): SemanticsMatcher = (hasText(label) or hasContentDescription(label)) and hasClickAction()

fun ComposeTestRule.await(text: String) =
    waitUntil(text, 10_000) { onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty() }

fun ComposeTestRule.awaitGone(text: String) =
    waitUntil("no $text", 10_000) { onAllNodesWithText(text).fetchSemanticsNodes().isEmpty() }

/** Waits until every picture in sight is there. Decoded ones come through Android's main queue, which a rule leaves alone. */
fun ComposeTestRule.awaitPictures(covers: Covers) {
    waitUntil("the pictures", 10_000) {
        shadowOf(Looper.getMainLooper()).idle()
        covers.awaited == 0
    }
    // The last one is drawn with the next frame of its window, which comes through the same queue.
    runOnIdle { for (window in WindowInspector.getGlobalWindowViews()) window.invalidate() }
    shadowOf(Looper.getMainLooper()).idle()
}

/** In which language Android gives these [words] of a node to a screen reader, or nothing where it does not say. */
fun SemanticsNode.languageOf(words: String): String {
    val view = (root as ViewRootForTest).view
    val text = checkNotNull(view.accessibilityNodeProvider.createAccessibilityNodeInfo(id)) { "Android does not know this node" }.text
    val from = text.indexOf(words)
    check(from >= 0) { "\"$words\" is not in \"$text\"" }
    return (text as? Spanned)?.getSpans(from, from + 1, LocaleSpan::class.java).orEmpty().joinToString { "${it.locale?.toLanguageTag()}" }
}

/** With a screen reader the controls over a page that fills the window stay, however long a slow computer takes to look at them. */
fun Context.turnOnScreenReader() = shadowOf(getSystemService(AccessibilityManager::class.java)).run {
    setEnabled(true)
    setTouchExplorationEnabled(true)
}

/** The camera of a phone on its side takes the left edge of the window. */
fun Activity.putCameraAtTheLeft() {
    shadowOf(Looper.getMainLooper()).idle()
    val camera = Insets.of((32 * resources.displayMetrics.density).roundToInt(), 0, 0, 0)
    window.decorView.dispatchApplyWindowInsets(WindowInsets.Builder().setInsets(WindowInsets.Type.displayCutout(), camera).build())
}

/** The keyboard takes this much of the lower edge of the window, in dp. */
fun Activity.raiseKeyboard(height: Int) {
    shadowOf(Looper.getMainLooper()).idle()
    val keyboard = Insets.of(0, 0, 0, (height * resources.displayMetrics.density).roundToInt())
    window.decorView.dispatchApplyWindowInsets(WindowInsets.Builder().setInsets(WindowInsets.Type.ime(), keyboard).setVisible(WindowInsets.Type.ime(), height > 0).build())
}

/** Whether something in this view keeps the screen on. */
fun View.keepsScreenOn(): Boolean = keepScreenOn || this is ViewGroup && (0 until childCount).any { getChildAt(it).keepsScreenOn() }

private fun ComposeTestRule.find(label: String, matcher: SemanticsMatcher = named(label)) = run {
    waitUntil(label, 10_000) { onAllNodes(matcher).fetchSemanticsNodes().isNotEmpty() }
    onAllNodes(matcher).onFirst()
}

/** The first of several that have the same name, such as a tab before a shelf. */
fun ComposeTestRule.press(label: String) {
    find(label).performClick()
    waitForIdle()
}

fun ComposeTestRule.pressTab(label: String) {
    find(label, named(label) and isSelectable()).performClick()
    waitForIdle()
}

/** The search in an open issue or book is a tab of the panel, which its button opens. */
fun ComposeTestRule.openSearch(panel: String = "Pages and bookmarks") {
    press(panel)
    pressTab("Search")
}

/** As a screen reader does it. A finger finds no button for it on the pages. */
fun ComposeTestRule.readOn() {
    find("Next page").performSemanticsAction(SemanticsActions.OnClick)
    waitForIdle()
}

/** The bar of an open issue or book that has this [control]. */
fun ComposeTestRule.barWith(control: String): SemanticsNodeInteraction =
    onNode(SemanticsMatcher.keyIsDefined(SemanticsProperties.TraversalIndex) and hasAnyChild(hasContentDescription(control)))

fun ComposeTestRule.hold(label: String) {
    find(label).performTouchInput { longClick() }
    waitForIdle()
}

/** As Android gives a key to the window on top. */
fun ComposeTestRule.pressKey(code: Int, isShift: Boolean = false) {
    for (action in listOf(KeyEvent.ACTION_DOWN, KeyEvent.ACTION_UP)) {
        val event = KeyEvent(0, 0, action, code, 0, if (isShift) KeyEvent.META_SHIFT_ON or KeyEvent.META_SHIFT_LEFT_ON else 0)
        runOnIdle { WindowInspector.getGlobalWindowViews().last().dispatchKeyEvent(event) }
    }
    waitForIdle()
}

/** Puts a finger on the handle that moves [song] and drags it by so many [rows], upwards when they are negative. It stays there. */
fun ComposeTestRule.startDragging(song: String, rows: Float) {
    // The merged node is the whole row.
    onNodeWithContentDescription("Move $song", useUnmergedTree = true).performTouchInput {
        down(center)
        moveBy(Offset(0f, if (rows < 0) -viewConfiguration.touchSlop else viewConfiguration.touchSlop))
        moveUnderFinger(rows)
    }
    waitForIdle()
}

/** The finger of [startDragging] goes on, whatever is under it now, and lets go. */
fun ComposeTestRule.endDragging(rows: Float) {
    onRoot().performTouchInput {
        moveUnderFinger(rows)
        up()
    }
    waitForIdle()
}

private fun TouchInjectionScope.moveUnderFinger(rows: Float) = repeat(10) { moveBy(Offset(0f, 56.dp.toPx() * rows / 10)) }
