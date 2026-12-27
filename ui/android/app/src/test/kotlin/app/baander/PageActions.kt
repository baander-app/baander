package app.baander

import android.os.Looper
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.ComposeTestRule
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performTouchInput
import app.baander.library.Covers
import org.robolectric.Shadows.shadowOf

/** What the tests do with the pages of the library, as a person does it. */
private fun named(label: String): SemanticsMatcher = (hasText(label) or hasContentDescription(label)) and hasClickAction()

fun ComposeTestRule.await(text: String) =
    waitUntil(text, 10_000) { onAllNodesWithText(text, substring = true).fetchSemanticsNodes().isNotEmpty() }

fun ComposeTestRule.awaitGone(text: String) =
    waitUntil("no $text", 10_000) { onAllNodesWithText(text).fetchSemanticsNodes().isEmpty() }

/** Waits until every picture in sight is there. Decoded ones come through Android's main queue, which a rule leaves alone. */
fun ComposeTestRule.awaitPictures(covers: Covers) = waitUntil("the pictures", 10_000) {
    shadowOf(Looper.getMainLooper()).idle()
    covers.awaited == 0
}

private fun ComposeTestRule.find(label: String) = run {
    waitUntil(label, 10_000) { onAllNodes(named(label)).fetchSemanticsNodes().isNotEmpty() }
    onAllNodes(named(label)).onFirst()
}

/** The first of several that have the same name, such as a tab before a shelf. */
fun ComposeTestRule.press(label: String) {
    find(label).performClick()
    waitForIdle()
}

fun ComposeTestRule.pressTab(label: String) {
    find(label).performScrollTo().performClick()
    waitForIdle()
}

fun ComposeTestRule.hold(label: String) {
    find(label).performTouchInput { longClick() }
    waitForIdle()
}
