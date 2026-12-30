package app.baander

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextInput
import app.baander.playing.SamplePlaying
import app.baander.playing.SamplePlaying.showSong
import app.baander.search.answerSearches
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonPrimitive
import org.junit.Assert.assertEquals
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.ParameterizedRobolectricTestRunner
import org.robolectric.ParameterizedRobolectricTestRunner.Parameters
import org.robolectric.RuntimeEnvironment

/**
 * Android has ended the app in the background and kept what the pages have saved. A new process has a new client core,
 * which reads everything from the server again, one part after the other.
 */
@RunWith(ParameterizedRobolectricTestRunner::class)
class RestorationTest(private val size: String) {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val android = StateRestorationTester(compose)
    private var app = library()
    private val core get() = app.core

    private fun library() = TestApp().also(SampleLibrary::into).also(SampleLibrary::answerSearches).also { app ->
        app.core.serve("library.songs") { asked ->
            val from = asked["cursor"]?.jsonPrimitive?.int ?: 0
            val rows = (from + 1..from + 100).map { """{"publicId":"many-$it","title":"Song $it","artistName":"Somebody","lengthText":"3:15"}""" }
            SampleLibrary.list(rows, total = 300, value = """{"next_cursor":"${from + 100}"}""")
        }
        app.core.serve("library.album") {
            val songs = (1..60).joinToString { """{"publicId":"long-$it","title":"Track $it","track":$it,"artistName":"Poul Krogh Trio"}""" }
            SampleLibrary.value("""{"publicId":"long","title":"Sixty Songs","artistName":"Poul Krogh Trio","playable":true,"songs":[$songs]}""")
        }
        app.core.serve("favorites.songs") { SampleLibrary.list((1..40).map { """{"publicId":"loved-$it","title":"Loved $it","artistName":"Somebody"}""" }) }
    }

    private fun open() {
        RuntimeEnvironment.setQualifiers("en-rUS-$size-notnight-mdpi")
        android.setContent { app.Content() }
        compose.await("Recently played")
    }

    private fun returnInANewProcess(prepare: TestApp.() -> Unit = {}) {
        val saved = app.keptByAndroid()
        app = library().apply(prepare).apply { this.saved = androidx.lifecycle.SavedStateHandle.createHandle(saved, null) }
        core.beSlow()
        android.emulateSavedInstanceStateRestore()
        for (name in core.slow) {
            core.arrive(name)
            compose.waitForIdle()
        }
        compose.awaitPictures(app.grethe.covers)
    }

    private fun scrollTo(index: Int, text: String) {
        compose.onNode(hasScrollToIndexAction() and !androidx.compose.ui.test.hasAnyAncestor(hasScrollToIndexAction())).performScrollToIndex(index)
        compose.await(text)
        compose.onNode(hasText(text) and !isSelectable()).assertIsDisplayed()
    }

    private fun assertOpen(section: String) = compose.onNode(hasText(section) and isSelectable()).assertIsSelected()

    @Test
    fun aSectionComesBackWhereItWasScrolledTo() {
        open()
        compose.pressTab("Songs")
        scrollTo(180, "Song 181")
        returnInANewProcess()
        assertOpen("Songs")
        compose.onNodeWithText("Song 181").assertIsDisplayed()
    }

    @Test
    fun aSectionWithShelvesAboveItsRowsComesBackWhereItWasScrolledTo() {
        open()
        compose.pressTab("Favorites")
        scrollTo(30, "Loved 30")
        returnInANewProcess()
        assertOpen("Favorites")
        compose.onNodeWithText("Loved 30").assertIsDisplayed()
    }

    @Test
    fun aStartPageComesBackAtItsShelf() {
        open()
        scrollTo(4, "Favorites")
        returnInANewProcess()
        compose.onNode(hasText("Favorites") and !isSelectable()).assertIsDisplayed()
        compose.press("Movies")
        compose.press("Music")
        compose.onNode(hasText("Favorites") and !isSelectable()).assertIsDisplayed()
    }

    @Test
    fun aPageOverTheLibraryComesBackWithTheWayThere() {
        open()
        compose.pressTab("Albums")
        compose.press("Ferry Hours")
        compose.await("Sixty Songs")
        scrollTo(40, "Track 41")
        returnInANewProcess()
        compose.onNodeWithText("Track 41").assertIsDisplayed()
        compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }
        compose.await("Ferry Hours")
        assertOpen("Albums")
    }

    @Test
    fun aSearchComesBackWithWhatWasTypedAndFound() {
        open()
        compose.press("Search")
        compose.onNodeWithContentDescription("Search your library").performTextInput("harb")
        compose.await("Harbour Watch")
        returnInANewProcess()
        assertOpen("Search")
        compose.onNodeWithContentDescription("Search your library").assertTextContains("harb")
        compose.await("Harbour Watch")
    }

    @Test
    fun aSearchComesBackAfterAVisitToWhatWasFound() {
        open()
        compose.press("Search")
        compose.onNodeWithContentDescription("Search your library").performTextInput("harb")
        compose.press("Harbour Watch")
        compose.await("Fog Signal")
        returnInANewProcess()
        compose.await("Fog Signal")
        compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }
        compose.await("Harbour Watch")
        compose.onNodeWithContentDescription("Search your library").assertTextContains("harb")
    }

    @Test
    fun theChosenSeasonAndTheSettingsComeBack() {
        open()
        compose.press("TV")
        compose.pressTab("Shows")
        compose.press("Harbour Watch")
        compose.pressTab("Season 2")
        compose.await("New Keeper")
        returnInANewProcess()
        assertOpen("Season 2")
        compose.await("New Keeper")
        compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }
        assertOpen("Shows")
    }

    @Test
    fun whatAPersonReadsOfTheSongComesBack() {
        core.showSong()
        open()
        if (size == PHONE) compose.onNode(SamplePlaying.strip).performClick()
        compose.press("Queue")
        val isOpen = { compose.onAllNodes(hasText("From Glass Harbour")).fetchSemanticsNodes().isNotEmpty() }
        val before = isOpen()
        returnInANewProcess { core.showSong() }
        assertEquals(before, isOpen())
    }

    companion object {
        private const val PHONE = "w412dp-h892dp-port"

        @JvmStatic
        @Parameters(name = "{0}")
        fun sizes() = listOf(PHONE, "w1280dp-h800dp-land")
    }
}
