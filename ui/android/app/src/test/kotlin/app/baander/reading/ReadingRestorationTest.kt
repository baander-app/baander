package app.baander.reading

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollToIndex
import androidx.lifecycle.SavedStateHandle
import app.baander.TestApp
import app.baander.await
import app.baander.press
import app.baander.pressTab
import app.baander.turnOnScreenReader
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Android has ended the app and kept what the pages have saved. The issue and the list of a title come back as they were. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReadingRestorationTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val android = StateRestorationTester(compose)
    private var app = TestApp()
    private var reading = SampleReading(app.core).also { it.into(app) }

    private fun openReading() {
        compose.activity.turnOnScreenReader()
        android.setContent { app.Content() }
        compose.await("Recently played")
        compose.press("Reading")
    }

    private fun returnInANewProcess(prepare: SampleReading.() -> Unit = {}) {
        val saved = app.keptByAndroid()
        app = TestApp().also { it.saved = SavedStateHandle.createHandle(saved, null) }
        reading = SampleReading(app.core).also { it.into(app) }.apply(prepare)
        app.core.beSlow()
        android.emulateSavedInstanceStateRestore()
        for (name in app.core.slow) {
            app.core.arrive(name)
            compose.waitForIdle()
        }
    }

    private fun awaitPages(shown: String) =
        compose.waitUntil(shown, 10_000) { compose.onAllNodesWithContentDescription(shown).fetchSemanticsNodes().isNotEmpty() }

    private fun readToPage14() {
        openReading()
        compose.press("Harbour Weekly")
        awaitPages("Page 12 of 64")
        repeat(2) { compose.press("Next page") }
        awaitPages("Page 14 of 64")
    }

    @Test
    fun anIssueOpensAtThePageThatTheServerHasNotHeardOf() {
        readToPage14()
        returnInANewProcess()
        awaitPages("Page 14 of 64")
        compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }
        compose.await("Continue reading")
    }

    @Test
    fun anIssueThatWasReadOnElsewhereMeanwhileGoesOnFromThere() {
        readToPage14()
        returnInANewProcess {
            pages["harbour-53"] = 40
            updatedAt = "2099-01-01T00:00:00+00:00"
        }
        awaitPages("Page 40 of 64")
        assertEquals(null, app.core.last("reading.goTo"))
    }

    @Test
    fun theIssuesOfATitleComeBackWhereTheyWereScrolledTo() {
        val manyIssues: SampleReading.() -> Unit = { serveManyIssues() }
        reading.manyIssues()
        openReading()
        compose.pressTab("All titles")
        compose.press("Harbour Weekly")
        compose.await("Issue 0")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(242)
        compose.await("Issue 240")
        returnInANewProcess(manyIssues)
        compose.await("Issue 240")
        compose.onNodeWithText("Issue 240").assertIsDisplayed()
    }
}
