package app.baander.listening

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextInput
import androidx.lifecycle.SavedStateHandle
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.press
import app.baander.pressTab
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Android has ended the app and kept what the pages have saved. What was looked for and scrolled to comes back. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ListeningRestorationTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val android = StateRestorationTester(compose)
    private var app = TestApp()
    private var listening = SampleListening(app.core).also { it.into(app) }

    private fun open(kind: String) {
        android.setContent { app.Content() }
        compose.await("Recently played")
        compose.press(kind)
    }

    private fun returnInANewProcess(prepare: SampleListening.() -> Unit = {}) {
        val saved = app.keptByAndroid()
        app = TestApp().also { it.saved = SavedStateHandle.createHandle(saved, null) }
        listening = SampleListening(app.core).also { it.into(app) }.apply(prepare)
        app.core.beSlow()
        android.emulateSavedInstanceStateRestore()
        for (name in app.core.slow) {
            app.core.arrive(name)
            compose.waitForIdle()
        }
    }

    @Test
    fun theSearchAndTheOrderOfAllBooksComeBack() {
        open("Audiobooks")
        compose.pressTab("All audiobooks")
        compose.press("Order: Title")
        compose.press("Author")
        compose.onNodeWithContentDescription("Search audiobooks").performTextInput("the")
        compose.awaitGone("Tide Tables for Beginners")
        returnInANewProcess()
        compose.await("Order: Author")
        compose.await("The Garden Under Glass")
        compose.onNodeWithContentDescription("Search audiobooks").assertTextContains("the")
        compose.onNodeWithText("Tide Tables for Beginners").assertDoesNotExist()
    }

    @Test
    fun theWordsInAShowComeBack() {
        open("Podcasts")
        compose.pressTab("All shows")
        compose.press("Harbour Talk")
        compose.onNodeWithContentDescription("Words of a title").performTextInput("fog")
        compose.awaitGone("Season 4")
        returnInANewProcess()
        compose.await("Season 3")
        compose.onNodeWithContentDescription("Words of a title").assertTextContains("fog")
        compose.onNodeWithText("Season 4").assertDoesNotExist()
    }

    @Test
    fun theEpisodesOfAShowComeBackWhereTheyWereScrolledTo() {
        val many: SampleListening.() -> Unit = { serveManyEpisodes() }
        listening.many()
        open("Podcasts")
        compose.pressTab("All shows")
        compose.press("Harbour Talk")
        compose.await("Episode 0")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(242)
        compose.await("Episode 240")
        returnInANewProcess(many)
        compose.await("Episode 240")
        compose.onNodeWithText("Episode 240").assertIsDisplayed()
    }
}
