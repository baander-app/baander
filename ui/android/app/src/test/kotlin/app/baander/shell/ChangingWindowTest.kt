package app.baander.shell

import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.platform.LocalWindowInfo
import androidx.compose.ui.platform.WindowInfo
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertCountEquals
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.filterToOne
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onAncestors
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.hold
import app.baander.playing.SamplePlaying
import app.baander.playing.SamplePlaying.serveLyrics
import app.baander.playing.SamplePlaying.showDevices
import app.baander.playing.SamplePlaying.showFilm
import app.baander.playing.SamplePlaying.showSong
import app.baander.playing.SamplePlaying.showStation
import app.baander.press
import app.baander.pressTab
import app.baander.search.answerSearches
import app.baander.viewing.SampleFilm
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The layouts of a phone and a tablet, and a window that goes from one to the other while the app runs. */
@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w1280dp-h1280dp-mdpi")
class ChangingWindowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also(SampleLibrary::into)
    private val core = app.core
    private val android = StateRestorationTester(compose)
    private var window by mutableStateOf(LYING)

    private fun open(size: DpSize) {
        window = size
        android.setContent {
            val whole = LocalWindowInfo.current
            val part = object : WindowInfo by whole {
                override val containerDpSize get() = window
            }
            CompositionLocalProvider(LocalWindowInfo provides part) { Box(Modifier.size(window)) { app.Content() } }
        }
        compose.await("Music")
    }

    private fun resize(size: DpSize) {
        window = size
        compose.waitForIdle()
    }

    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }

    private fun has(text: String) = compose.onAllNodesWithText(text).fetchSemanticsNodes().isNotEmpty()
    private fun hasSidebar() = has("Account and settings")
    private fun hasStrip() = compose.onAllNodes(SamplePlaying.strip).fetchSemanticsNodes().isNotEmpty()
    private fun isPanelOpen() = compose.onAllNodes(PANEL).fetchSemanticsNodes().isNotEmpty()

    /** An album with so many songs that a person has to look for theirs. */
    private fun serveLongAlbum() = core.serve("library.album") {
        val songs = (1..60).joinToString { """{"publicId":"long-$it","title":"Song $it","track":$it,"artistName":"Ola Brandt Trio"}""" }
        SampleLibrary.value("""{"publicId":"long","title":"Sixty Songs","artistName":"Ola Brandt Trio","playable":true,"songs":[$songs]}""")
    }

    @Test
    fun anAlbumKeepsItsPositionWhenTheWindowChangesAndWhenAndroidMakesTheActivityAgain() {
        serveLongAlbum()
        open(LYING)
        compose.press("Albums")
        compose.press("Ferry Hours")
        compose.await("Sixty Songs")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(40)
        compose.onNodeWithText("Song 41").assertIsDisplayed()
        assertTrue(hasSidebar())

        for (size in listOf(NARROW, LYING, UPRIGHT, FOLDED, UNFOLDED)) {
            resize(size)
            compose.onNodeWithText("Song 41").assertIsDisplayed()
            compose.onNodeWithText("Song 40").assertIsDisplayed()
            assertEquals("$size", size == LYING || size == UPRIGHT, hasSidebar())
        }
        window = LYING
        android.emulateSavedInstanceStateRestore()
        compose.await("Song 41")
        compose.onNodeWithText("Song 41").assertIsDisplayed()
        window = NARROW
        android.emulateSavedInstanceStateRestore()
        compose.onNodeWithText("Song 41").assertIsDisplayed()
        back()
        compose.await("Ferry Hours")
        compose.onNodeWithText("Albums").assertIsSelected()
    }

    @Test
    fun aGridKeepsItsPositionWithMoreColumns() {
        core.serve("library.albums") { asked ->
            val page = asked["page"]?.toString()?.toInt() ?: 1
            val rows = ((page - 1) * 100 until page * 100).map { """{"publicId":"slate","title":"Album $it","artistName":"Somebody"}""" }
            SampleLibrary.list(rows, total = 1000)
        }
        open(FOLDED)
        compose.pressTab("Albums")
        compose.await("Album 0")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(600)
        compose.await("Album 600")
        for (size in listOf(LYING, UPRIGHT, FOLDED)) {
            resize(size)
            compose.await("Album 600")
            compose.onNodeWithText("Album 600").assertIsDisplayed()
            android.emulateSavedInstanceStateRestore()
            compose.await("Album 600")
            compose.onNodeWithText("Album 600").assertIsDisplayed()
        }
    }

    @Test
    fun theSidebarHoldsSearchTheKindsAndTheSectionsOfTheOpenOne() {
        open(LYING)
        val entries = { compose.onAllNodes(isSelectable()).fetchSemanticsNodes().map { "${it.config[SemanticsProperties.Text].single()}" } }
        assertEquals(
            listOf("Search", "Music", "Home", "Albums", "Artists", "Songs", "Playlists", "Genres", "Favorites", "Movies", "TV", "Radio", "Account and settings"),
            entries(),
        )
        compose.press("Songs")
        compose.await("After the Frost")
        compose.press("Movies")
        compose.press("Genres")
        compose.await("Comedy")
        assertEquals(listOf("Search", "Music", "Movies", "Home", "All movies", "Genres", "Favorites", "TV", "Radio", "Account and settings"), entries())
        compose.press("Music")
        compose.onNodeWithText("After the Frost").assertIsDisplayed()

        // A section leads back from an item, and the settings are a place of their own.
        compose.press("Albums")
        compose.press("Ferry Hours")
        compose.await("First Boat")
        compose.press("Albums")
        compose.awaitGone("First Boat")
        compose.press("Account and settings")
        compose.await("Equalizer")
        compose.onNodeWithText("Account and settings").assertIsSelected()
        compose.onAllNodesWithText("Albums").assertCountEquals(1)
        resize(NARROW)
        compose.onNodeWithText("Equalizer").assertIsDisplayed()
    }

    @Test
    fun whatIsTypedAndFoundStays() {
        SampleLibrary.answerSearches(app)
        open(NARROW)
        compose.press("Search")
        compose.onNodeWithContentDescription("Search your library").performTextInput("harb")
        compose.await("Harbour Watch")
        resize(UPRIGHT)
        compose.onNodeWithContentDescription("Search your library").assertTextContains("harb")
        compose.onNodeWithText("Harbour Watch").assertIsDisplayed()
        compose.onNode(hasText("Search") and isSelectable()).assertIsSelected()
        android.emulateSavedInstanceStateRestore()
        compose.onNodeWithText("Harbour Watch").assertIsDisplayed()
        resize(NARROW)
        compose.onNodeWithContentDescription("Search your library").assertTextContains("harb")
        compose.onNodeWithText("Harbour Watch").assertIsDisplayed()
    }

    @Test
    fun anUprightTabletStartsWithoutThePanelWhichThenLiesOverThePage() {
        core.showSong()
        serveLongAlbum()
        open(UPRIGHT)
        compose.press("Albums")
        compose.press("Ferry Hours")
        compose.await("Song 1")
        assertTrue(!isPanelOpen())
        val before = compose.onNodeWithText("Song 1").getUnclippedBoundsInRoot()

        compose.onNodeWithContentDescription("Queue").assertIsOff().performClick()
        assertTrue(isPanelOpen())
        compose.await("Boats We Didn’t Take")
        assertEquals(before, compose.onNodeWithText("Song 1").getUnclippedBoundsInRoot())
        compose.onNodeWithContentDescription("Queue").assertIsOn()

        // Back closes it, and only then leaves the album.
        back()
        assertTrue(!isPanelOpen())
        assertTrue(has("Song 1"))

        // Lying it stands beside the page, and upright it is closed again.
        resize(LYING)
        assertTrue(isPanelOpen())
        assertTrue(compose.onNodeWithText("Song 1").getUnclippedBoundsInRoot().right < compose.onNodeWithText("Queue").getUnclippedBoundsInRoot().left)
        resize(UPRIGHT)
        assertTrue(!isPanelOpen())
    }

    @Test
    fun aPersonClosesThePanelBesideThePageAndItStaysClosed() {
        core.showSong()
        core.serveLyrics()
        open(LYING)
        assertTrue(isPanelOpen())
        compose.onNodeWithContentDescription("Lyrics").performClick()
        compose.await("If I break you")
        compose.onNodeWithText("Lyrics").assertIsSelected()
        compose.onNodeWithContentDescription("Queue").assertIsOff()
        compose.onNodeWithContentDescription("Lyrics").assertIsOn().performClick()
        assertTrue(!isPanelOpen())
        compose.press("Movies")
        resize(UPRIGHT)
        resize(LYING)
        android.emulateSavedInstanceStateRestore()
        assertTrue(!isPanelOpen())
        compose.onNodeWithContentDescription("Lyrics").performClick()
        compose.await("If I break you")
    }

    @Test
    fun whatAPersonReadsOfTheSongGoesAlongWhenAPhoneIsUnfolded() {
        core.showSong()
        core.serveLyrics()
        open(FOLDED)
        compose.onNode(SamplePlaying.strip).performClick()
        compose.press("Lyrics")
        compose.await("If I break you")
        resize(UPRIGHT)
        assertTrue(isPanelOpen())
        compose.onNodeWithText("Lyrics").assertIsSelected()
        resize(FOLDED)
        compose.onNodeWithText("Lyrics").assertIsSelected()
        compose.press("Close")
        compose.press("Movies")
        // The panel beside the page does not become a page that covers the library.
        resize(LYING)
        assertTrue(isPanelOpen())
        resize(FOLDED)
        assertTrue(hasStrip())
        compose.onAllNodesWithContentDescription("Close").assertCountEquals(0)
    }

    @Test
    fun aQueueThatIsBeingEditedGoesOnInEveryLayout() {
        core.showSong()
        val songs = (1..60).joinToString { """{"publicId":"q$it","title":"Queued $it","artistName":"Mira Solberg","length":200}""" }
        core.show("queue", """{"tracks":[$songs],"index":0,"name":"Glass Harbour"}""")
        open(FOLDED)
        compose.onNode(SamplePlaying.strip).performClick()
        compose.press("Queue")
        compose.press("Edit")
        compose.onNodeWithText("Queued 1").onAncestors().filterToOne(hasScrollToIndexAction()).performScrollToIndex(40)
        compose.onNodeWithText("Queued 40").assertIsDisplayed()
        // A phone that is turned and unfolded, and a tablet that is turned.
        for (size in listOf(SIDEWAYS, FOLDED, UPRIGHT, LYING)) {
            resize(size)
            compose.onNodeWithText("Queued 40").assertIsDisplayed()
            compose.onNodeWithContentDescription("Remove Queued 40").assertIsDisplayed()
        }
        android.emulateSavedInstanceStateRestore()
        compose.onNodeWithContentDescription("Remove Queued 40").assertIsDisplayed()
    }

    @Test
    fun theLyricsStayWhereAPersonHasScrolledThemWhenThePhoneIsTurned() {
        core.showSong(position = 1.0)
        core.serveLyrics("""{"hasText":true,"lines":[${(0..60).joinToString { """{"timestamp":${it * 5},"timeText":"0:00","content":"Line $it"}""" }}]}""")
        open(FOLDED)
        compose.onNode(SamplePlaying.strip).performClick()
        compose.press("Lyrics")
        compose.onNodeWithText("Line 1").onAncestors().filterToOne(hasScrollToIndexAction()).performScrollToIndex(40)
        for (size in listOf(SIDEWAYS, FOLDED)) {
            resize(size)
            compose.onNodeWithText("Line 40").assertIsDisplayed()
        }
    }

    @Test
    fun theConsoleDoesWhatThePageOfAPhoneDoes() {
        core.showSong(isRemote = true)
        core.showDevices(isTvActive = true)
        open(UPRIGHT)
        assertTrue(!hasStrip())
        val said = mapOf(
            "Shuffle" to "queue.toggleShuffle", "Previous" to "playback.previous", "Pause" to "playback.toggle", "Next" to "playback.next",
            "Repeat" to "queue.toggleRepeat", "Favorite" to "favorites.set",
        )
        for ((label, name) in said) {
            compose.press(label)
            compose.waitUntil(name) { core.last(name) != null }
        }
        compose.onNodeWithContentDescription("Position").assertIsDisplayed()
        compose.await("On Living room TV")
        compose.press("Play here")
        compose.waitUntil { core.last("playback.playHere") != null }
        compose.press("Play on another device")
        compose.await("This tablet")
        compose.onNodeWithText("Study").assertIsDisplayed()
        back()

        compose.press("Queue")
        compose.await("From Glass Harbour")
        compose.press("Edit")
        compose.press("Remove Boats We Didn’t Take")
        compose.waitUntil { core.last("queue.remove") != null }
        compose.press("Done")
        compose.hold("Salt on the Windowpane")
        compose.await("Remove from queue")
    }

    @Test
    fun aStationAndAFilmOnTheTvHaveFewerButtons() {
        core.showStation()
        open(LYING)
        compose.await("Live")
        compose.onNodeWithText("A station has no queue.").assertIsDisplayed()
        for (label in listOf("Next", "Shuffle", "Favorite", "Position")) compose.onAllNodesWithContentDescription(label).assertCountEquals(0)

        core.showDevices(isTvActive = true)
        core.showFilm(isRemote = true)
        compose.await("The Lamp Keeper")
        assertTrue(!isPanelOpen())
        for (label in listOf("Next", "Queue", "Lyrics")) compose.onAllNodesWithContentDescription(label).assertCountEquals(0)
        compose.onNodeWithContentDescription("Position").assertIsDisplayed()
        compose.press("Pause")
        compose.waitUntil { core.last("playback.toggle") != null }
    }

    @Test
    fun aTabletOnWhichNothingWasPlayedHasNoConsoleAndNoPanel() {
        core.show("playback", """{"kind":"","playing":false}""")
        open(LYING)
        compose.await("Recently played")
        assertTrue(!isPanelOpen())
        for (label in listOf("Play", "Queue", "Play on another device")) compose.onAllNodesWithContentDescription(label).assertCountEquals(0)
        core.showSong()
        compose.await("Glass Harbour")
        compose.waitUntil { isPanelOpen() }
    }

    @Test
    fun aPhoneHeldSidewaysKeepsTheWordsAndTheStrip() {
        core.showSong()
        open(FOLDED)
        resize(SIDEWAYS)
        assertTrue(!hasSidebar())
        assertTrue(hasStrip())
        for (word in listOf("Music", "Movies", "TV", "Radio", "Search")) compose.onNode(hasText(word) and isSelectable()).assertIsDisplayed()
    }

    @Test
    fun aFilmHasTheWholeWindow() {
        val film = SampleFilm(core)
        core.showSong()
        open(LYING)
        film.tell()
        compose.await("A Light on Skerry Nine")
        // With music everything around the pages of the library would be there again.
        core.showSong()
        for (size in listOf(LYING, UPRIGHT, NARROW, SIDEWAYS)) {
            resize(size)
            assertTrue("$size", !hasSidebar() && !hasStrip() && !isPanelOpen() && !has("Radio"))
        }
        resize(LYING)
        back()
        assertTrue(hasSidebar() && isPanelOpen())
        compose.onNode(hasText("Home") and isSelectable()).assertIsSelected()
    }

    /** The core asks for the libraries again when the activity is made again, and when the app comes back from the background. */
    @Test
    fun theLibraryStaysWhileTheCoreReadsAgainWhatTheAccountCanSee() {
        open(FOLDED)
        compose.pressTab("Songs")
        compose.await("After the Frost")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(9)
        val before = compose.onNodeWithText("Night Index").getUnclippedBoundsInRoot()
        core.show("library.mediaTypes", """{"value":{"types":["music","movies","tv"],"filled":null}}""")
        compose.waitForIdle()
        compose.onNode(hasText("Movies") and isSelectable()).assertIsDisplayed()
        assertEquals(before, compose.onNodeWithText("Night Index").getUnclippedBoundsInRoot())
        core.show("library.mediaTypes", """{"value":{"types":["music","movies","tv"],"filled":["music"]}}""")
        compose.awaitGone("Movies")
        assertEquals(before, compose.onNodeWithText("Night Index").getUnclippedBoundsInRoot())
    }

    private companion object {
        val PANEL = SemanticsMatcher.expectValue(SemanticsProperties.PaneTitle, "Queue and lyrics")

        /** A tablet in both directions, a phone in both directions, and what a foldable is when it is open. */
        val LYING = DpSize(1280.dp, 800.dp)
        val UPRIGHT = DpSize(800.dp, 1280.dp)
        val FOLDED = DpSize(412.dp, 892.dp)
        val SIDEWAYS = DpSize(892.dp, 412.dp)
        val UNFOLDED = DpSize(701.dp, 841.dp)

        /** Half of a tablet, beside another app. */
        val NARROW = DpSize(600.dp, 800.dp)
    }
}
