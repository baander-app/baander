package app.baander.library

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.assertHasNoClickAction
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.StateRestorationTester
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performCustomAccessibilityActionWithLabel
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextInput
import app.baander.GRETHE
import app.baander.PUBLIC_SERVER
import app.baander.Page
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.awaitPictures
import app.baander.core.perform
import app.baander.endDragging
import app.baander.hold
import app.baander.press
import app.baander.pressTab
import app.baander.session
import app.baander.startDragging
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Getting around in the library, and what is done with its items. */
@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class LibraryFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp().also(SampleLibrary::into)
    private val core = app.core

    private fun open() = compose.setContent { app.Content() }
    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun words() = listOf("Music", "Movies", "TV", "Radio", "Search").filter {
        compose.onAllNodes(hasText(it) and isSelectable()).fetchSemanticsNodes().isNotEmpty()
    }

    @Test
    fun anAccountThatCanSeeMusicOnlyIsOfferedMusicRadioAndSearch() {
        core.show("library.mediaTypes", """{"value":{"types":["music","movies","tv"],"filled":["music"]}}""")
        open()
        compose.await("Recently played")
        assertEquals(listOf("Music", "Radio", "Search"), words())
        core.show("library.mediaTypes", """{"value":{"types":["music","movies","tv"],"filled":["music","tv"]}}""")
        compose.await("TV")
        assertEquals(listOf("Music", "TV", "Radio", "Search"), words())
    }

    @Test
    fun anAccountWithoutALibraryStillHasRadio() {
        core.show("library.mediaTypes", """{"value":{"types":["music"],"filled":[]}}""")
        open()
        compose.await("Nothing to play yet")
        compose.press("Radio")
        compose.await("Radio Kysten")
        back()
        compose.await("Nothing to play yet")
    }

    @Test
    fun aKindOpensAtTheSectionLastShownInIt() {
        open()
        compose.pressTab("Artists")
        compose.await("Holm & Birk")
        compose.press("TV")
        compose.await("Up next")
        compose.press("Music")
        compose.await("Holm & Birk")
        compose.onNodeWithText("Artists").assertIsSelected()

        // Back leads to the first section, and not through the kinds that were open before.
        back()
        compose.await("Recently played")
        assertFalse(compose.runOnIdle { compose.activity.isFinishing })
        back()
        assertTrue(compose.runOnIdle { compose.activity.isFinishing })
    }

    @Test
    fun aWordLeadsBackFromAnItemToItsSectionAndThenToTheFirstOne() {
        open()
        compose.pressTab("Albums")
        compose.press("Ferry Hours")
        compose.await("First Boat")
        compose.press("Music")
        compose.awaitGone("First Boat")
        compose.onNodeWithText("Albums").assertIsSelected()
        compose.press("Music")
        compose.onNodeWithText("Home").assertIsSelected()
    }

    @Test
    fun backFromAnAlbumReturnsToTheGridAtItsPosition() {
        core.serve("library.albums") { asked ->
            val page = asked["page"]?.toString()?.toInt() ?: 1
            val rows = ((page - 1) * 100 until page * 100).map { """{"publicId":"slate","title":"Album $it","artistName":"Somebody"}""" }
            SampleLibrary.list(rows, total = 1000)
        }
        open()
        compose.pressTab("Albums")
        compose.await("Album 0")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(700)
        compose.press("Album 702")
        compose.await("Tram No. 6")
        back()
        compose.await("Album 702")
        compose.onNodeWithText("Album 702").assertIsDisplayed()
        assertTrue(compose.onAllNodesWithText("Album 0").fetchSemanticsNodes().isEmpty())
    }

    @Test
    fun aSongIsPlayedWithThoseAroundItAndAnAlbumFromTheSongOn() {
        open()
        compose.pressTab("Songs")
        compose.press("Antenna Hill")
        compose.waitUntil { core.last("queue.start") != null }
        assertTrue(core.last("music.tracks")!!.startsWith("""{"kind":"songs","songs":[{"publicId":"bloom-1""""))
        assertTrue(core.last("music.tracks")!!.contains(""""index":2,"shuffle":false"""))
        assertEquals("""{"sourceId":"source","name":"Name","tracks":[{"publicId":"songs"}],"index":2,"notice":""}""", core.last("queue.start"))

        compose.pressTab("Albums")
        compose.press("Brushes on Slate")
        compose.press("Tram No. 6")
        compose.waitUntil { core.last("queue.start")!!.contains("album") }
        assertTrue(core.last("music.tracks")!!.endsWith(""""index":1,"shuffle":false}"""))
        compose.press("Shuffle")
        compose.waitUntil { core.last("music.tracks")!!.endsWith(""""shuffle":true}""") }
    }

    @Test
    fun holdingASongOpensItsMenuAndAddToQueueChangesTheQueue() {
        open()
        compose.pressTab("Songs")
        compose.hold("Antenna Hill")
        for (entry in listOf("Play next", "Add to queue", "Add to playlist…", "Add to favorites", "Go to album")) compose.onNodeWithText(entry).assertIsDisplayed()
        compose.press("Add to queue")
        compose.await("Added to the queue.")
        assertEquals("""{"tracks":[{"publicId":"song"}],"next":false}""", core.last("queue.add"))
        assertTrue(core.last("music.tracks")!!.contains(""""publicId":"tide-1""""))

        compose.hold("Antenna Hill")
        compose.press("Play next")
        compose.waitUntil { core.last("queue.add")!!.contains(""""next":true""") }
        compose.hold("Antenna Hill")
        compose.press("Go to album")
        compose.await("Low Tide Radio")
    }

    @Test
    fun anAlbumLeadsToItsArtist() {
        open()
        compose.pressTab("Albums")
        compose.hold("Ferry Hours")
        compose.press("Go to artist")
        compose.await("1 album")
        compose.press("Ferry Hours")
        compose.press("Kajplads 9")
        compose.await("1 album")
    }

    @Test
    fun anAlbumLeadsNowhereWhenItsArtistIsNotKnown() {
        core.answer("library.albumArtist") { """{"publicId":null}""" }
        open()
        compose.pressTab("Albums")
        compose.hold("Ferry Hours")
        compose.await("Add to favorites")
        compose.onNodeWithText("Go to artist").assertDoesNotExist()
        compose.press("Add to favorites")
        compose.press("Ferry Hours")
        compose.await("First Boat")
        compose.onNodeWithText("Kajplads 9").assertHasNoClickAction()
    }

    @Test
    fun theMenuOfAFavoriteTakesItOutAgain() {
        core.serve("favorites.state") { SampleLibrary.value("""{"publicId":"tide-1","favorite":true}""") }
        open()
        compose.pressTab("Songs")
        compose.hold("Antenna Hill")
        compose.press("Remove from favorites")
        compose.waitUntil { core.last("favorites.set") != null }
        assertEquals("""{"kind":"song","publicId":"tide-1","favorite":false}""", core.last("favorites.set"))
    }

    @Test
    fun aPlaylistIsCreatedGetsASongLosesItAndChangesItsOrder() {
        open()
        compose.pressTab("Playlists")
        compose.press("New playlist")
        compose.onNodeWithText("Name").performTextInput("Boat trip")
        compose.press("Create")
        compose.await("Playlist created.")
        compose.await("This playlist has no songs yet. Hold a song")
        back()

        compose.pressTab("Songs")
        for (song in listOf("After the Frost", "Antenna Hill", "Breakwater")) {
            compose.hold(song)
            compose.press("Add to playlist…")
            compose.press("Boat trip")
            compose.waitUntil { core.calls.count { it.startsWith("playlists.addSongs") } == listOf("After the Frost", "Antenna Hill", "Breakwater").indexOf(song) + 1 }
        }

        compose.pressTab("Playlists")
        compose.press("Boat trip")
        compose.hold("Antenna Hill")
        compose.press("Remove from this playlist")
        compose.await("Song removed.")
        compose.awaitGone("Antenna Hill")
        compose.press("Undo")
        compose.await("Antenna Hill")

        compose.press("Edit")
        compose.onNodeWithContentDescription("Move Antenna Hill").performCustomAccessibilityActionWithLabel("Move up")
        compose.waitUntil { core.last("playlists.reorder") != null }
        assertTrue(core.last("playlists.reorder")!!.startsWith("""{"publicId":"new","songIds":["tide-1","bloom-1","tide-2"],"expectedRevision":"r"""))
        compose.onNodeWithContentDescription("Remove Breakwater").performClick()
        compose.awaitGone("Breakwater")
        compose.press("Done")
        compose.onNodeWithContentDescription("Move Antenna Hill").assertDoesNotExist()
    }

    @Test
    fun aRefusedOrderIsTakenBack() {
        core.refuse("playlists.reorder", "The playlist has changed. Try again.")
        open()
        compose.pressTab("Playlists")
        compose.press("Sunday, slowly")
        val order = { app.grethe.playlist(Page.Playlist("sunday")).songs.map { it.title } }
        val before = order()
        compose.press("Edit")
        compose.onNodeWithContentDescription("Move ${before[0]}").performCustomAccessibilityActionWithLabel("Move down")
        compose.await("The playlist has changed. Try again.")
        assertEquals(before, order())
    }

    private fun orderOf(playlist: String) = app.grethe.playlist(Page.Playlist(playlist)).songs.map { it.title }

    @Test
    fun aSecondMoveWaitsForTheFirstAndIsMadeFromItsRevision() {
        open()
        compose.pressTab("Playlists")
        compose.press("Sunday, slowly")
        val (a, b, c, d, e) = orderOf("sunday")
        compose.press("Edit")
        core.isAnswering = false
        repeat(3) { compose.onNodeWithContentDescription("Move $a").performCustomAccessibilityActionWithLabel("Move down") }
        assertEquals(listOf(b, c, d, a, e), orderOf("sunday"))
        assertEquals(1, core.calls.count { it.startsWith("playlists.reorder") })
        core.isAnswering = true
        compose.waitForIdle()
        // One request takes the last two moves along.
        assertEquals(2, core.calls.count { it.startsWith("playlists.reorder") })
        assertEquals(listOf(b, c, d, a, e), orderOf("sunday"))
        compose.onNodeWithText("The playlist changed", substring = true).assertDoesNotExist()

        putFirstSongLastElsewhere()
        assertEquals(listOf(c, d, a, e, b), orderOf("sunday"))
    }

    @Test
    fun aSecondMoveIsSavedAlsoWhenThePageIsLeftBeforeTheFirstIsAnswered() {
        open()
        compose.pressTab("Playlists")
        compose.press("Sunday, slowly")
        val ids = app.grethe.playlist(Page.Playlist("sunday")).songs.map { it.id }
        val first = orderOf("sunday").first()
        compose.press("Edit")
        core.isAnswering = false
        repeat(2) { compose.onNodeWithContentDescription("Move $first").performCustomAccessibilityActionWithLabel("Move down") }
        back()
        core.isAnswering = true
        compose.waitUntil("the second save") { core.calls.count { it.startsWith("playlists.reorder") } == 2 }
        val moved = listOf(ids[1], ids[2], ids[0], ids[3], ids[4])
        assertTrue(core.last("playlists.reorder")!!.contains(moved.joinToString(",") { "\"$it\"" }))
        compose.waitForIdle()
        assertTrue("Nothing is followed any more.", core.following.none { it.startsWith("library.playlist {") })
    }

    /** Somebody else changes the playlist "Sunday, slowly". */
    private fun putFirstSongLastElsewhere() {
        val shown = app.grethe.playlist(Page.Playlist("sunday")).playlist.value!!
        val songs = shown.items("songs").map { it.id }
        runBlocking {
            core.perform("playlists.reorder", "publicId" to "sunday", "songIds" to songs.drop(1) + songs.first(), "expectedRevision" to shown.text("revision"))
        }
        compose.waitForIdle()
    }

    @Test
    fun aSongThatIsDraggedAwayAndBackChangesNothing() {
        open()
        compose.pressTab("Playlists")
        compose.press("Sunday, slowly")
        val (a, b, c, d, e) = orderOf("sunday")
        compose.press("Edit")
        compose.startDragging(e, rows = -1f)
        assertEquals(listOf(a, b, c, e, d), orderOf("sunday"))
        compose.endDragging(rows = 1f)
        assertEquals(listOf(a, b, c, d, e), orderOf("sunday"))
        assertEquals(null, core.last("playlists.reorder"))
        putFirstSongLastElsewhere()
        assertEquals(listOf(b, c, d, e, a), orderOf("sunday"))
    }

    @Test
    fun aSongIsDraggedOnWhenTheServerAnswersTheMoveBeforeIt() {
        open()
        compose.pressTab("Playlists")
        compose.press("Sunday, slowly")
        val (a, b, c, d, e) = orderOf("sunday")
        compose.press("Edit")
        core.isAnswering = false
        compose.onNodeWithContentDescription("Move $a").performCustomAccessibilityActionWithLabel("Move down")
        compose.startDragging(e, rows = -1f)
        assertEquals(listOf(b, a, c, e, d), orderOf("sunday"))
        core.isAnswering = true
        compose.waitForIdle()
        compose.endDragging(rows = -1f)
        assertEquals(listOf(b, a, e, c, d), orderOf("sunday"))
        val shown = app.grethe.playlist(Page.Playlist("sunday")).playlist
        assertEquals("The server has it.", listOf(b, a, e, c, d), shown.value!!.items("songs").map { it.title })
    }

    @Test
    fun aDragEndsWhenTheMoveBeforeItIsRefused() {
        core.refuse("playlists.reorder", "The playlist has changed. Try again.")
        open()
        compose.pressTab("Playlists")
        compose.press("Sunday, slowly")
        val before = orderOf("sunday")
        compose.press("Edit")
        core.isAnswering = false
        compose.onNodeWithContentDescription("Move ${before[0]}").performCustomAccessibilityActionWithLabel("Move down")
        compose.startDragging(before[4], rows = -1f)
        core.isAnswering = true
        compose.waitForIdle()
        compose.endDragging(rows = -1f)
        assertEquals(before, orderOf("sunday"))
        assertEquals(1, core.calls.count { it.startsWith("playlists.reorder") })
    }

    @Test
    fun theNameOfANewPlaylistStaysWhenAndroidMakesTheActivityAgain() {
        val android = StateRestorationTester(compose)
        android.setContent { app.Content() }
        compose.pressTab("Songs")
        compose.hold("Antenna Hill")
        compose.press("Add to playlist…")
        compose.press("New playlist")
        compose.onNodeWithText("Name").performTextInput("Boat trip")
        android.emulateSavedInstanceStateRestore()
        compose.await("Boat trip")
        compose.press("Create")
        compose.waitUntil { core.last("playlists.create") != null }
        assertEquals("""{"name":"Boat trip","songIds":["tide-1"]}""", core.last("playlists.create"))

        // The next song begins at the list of playlists.
        compose.hold("Antenna Hill")
        compose.press("Add to playlist…")
        compose.onNodeWithText("Sunday, slowly").assertIsDisplayed()
    }

    @Test
    fun aMenuDoesNotLeadToThePageItIsOn() {
        open()
        compose.pressTab("Albums")
        compose.press("Ferry Hours")
        compose.hold("First Boat")
        compose.await("Add to queue")
        compose.onNodeWithText("Go to album").assertDoesNotExist()
        compose.press("Add to queue")
        compose.press("Kajplads 9")
        compose.await("1 album")
        compose.hold("Ferry Hours")
        compose.await("Add to queue")
        compose.onNodeWithText("Go to artist").assertDoesNotExist()
        compose.press("Add to queue")

        for ((kind, section, title) in listOf(Triple("Movies", "All movies", "The Lamp Keeper"), Triple("TV", "Shows", "Harbour Watch"))) {
            compose.press(kind)
            compose.pressTab(section)
            compose.hold(title)
            compose.press("Details")
            compose.await(if (kind == "TV") "2 seasons" else "1h 52m")
            compose.hold(title)
            compose.await("Mark as watched")
            compose.onNodeWithText("Details").assertDoesNotExist()
            compose.press("Mark as watched")
        }
    }

    @Test
    fun lookingAtAnotherServerLeavesThePlaceInTheLibraryAlone() {
        app.allowNetwork()
        open()
        compose.press("Movies")
        compose.pressTab("All movies")
        compose.press("Settings")
        compose.onNode(hasText("Server") and hasClickAction()).performScrollTo().performClick()
        compose.await("Or type an address")
        back()
        compose.await("Appearance")
        back()
        compose.await("Orchard Rules")
        compose.onNodeWithText("All movies").assertIsSelected()

        // Whoever signs in again begins at the library.
        core.show("session", session(PUBLIC_SERVER))
        compose.await("Password")
        core.show("session", session(PUBLIC_SERVER, GRETHE))
        compose.await("Recently played")
    }

    @Test
    fun aLongListStandsWhereItWasWhenAnAlbumOfItIsLeft() {
        core.serve("library.albums", SampleLibrary::manyAlbums)
        open()
        compose.pressTab("Albums")
        compose.await("Album 0")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(700)
        compose.press("Album 700")
        compose.await("Hat on the Radiator")
        core.isAnswering = false
        back()
        compose.onNodeWithText("Album 700").assertIsDisplayed()
    }

    @Test
    fun aFilmGoesOnWhereItWasLeftOrStartsOver() {
        open()
        compose.press("Movies")
        compose.press("The Lamp Keeper")
        compose.waitUntil { core.last("video.open") != null }
        assertEquals("""{"videoId":"video-lamp","titleKind":"movie","titleId":"lamp","title":"The Lamp Keeper","position":2830.0}""", core.last("video.open"))
        compose.pressTab("All movies")
        compose.press("The Lamp Keeper")
        compose.press("Start over")
        compose.waitUntil { core.last("video.open")!!.endsWith(""""position":0.0}""") }
    }

    @Test
    fun theSeasonsOfASeriesAreTabsAndAnEpisodePlays() {
        open()
        compose.press("TV")
        compose.pressTab("Shows")
        compose.press("Harbour Watch")
        compose.press("Season 2")
        compose.await("New Keeper")
        compose.press("New Keeper")
        compose.waitUntil { core.last("video.open") != null }
        assertTrue(core.last("video.open")!!.startsWith("""{"videoId":"v1","titleKind":"episode","titleId":"s2-e1""""))
    }

    @Test
    fun aPersonGetsStationsByChoosingACountry() {
        core.serve("radio.starredStations") { SampleLibrary.list(emptyList()) }
        core.serve("radio.countries") { SampleLibrary.countries() }
        core.answer("radio.subscribe") {
            core.serve("radio.countries") { SampleLibrary.countries("NO") }
            core.changed()
            "null"
        }
        open()
        compose.press("Radio")
        compose.press("Show stations")
        compose.press("Choose countries")
        compose.press("Norway")
        compose.waitUntil { core.last("radio.subscribe") == """{"countryCode":"NO"}""" }
        back()
        compose.press("Radio Kysten")
        compose.waitUntil { core.last("radio.play") != null }
        assertTrue(core.following.any { it == """radio.stations {"country":"NO","limit":100}""" })
        compose.hold("Radio Kysten")
        compose.press("Add to starred")
        compose.waitUntil { core.last("radio.star") == """{"stationId":"kysten"}""" }
    }

    @Test
    fun oneShelfThatFailsLeavesTheOthersAndCanBeReadAgain() {
        core.serve("activity.notPlayed") { """{"rows":[],"failure":{"message":"The albums could not be loaded.","code":"server_error"}}""" }
        open()
        compose.await("Recently played")
        compose.await("The albums could not be loaded.")
        compose.press("Try again")
        assertEquals("activity.notPlayed retry", core.calls.last { it.endsWith("retry") })
    }

    @Test
    fun aSongThatWasSkippedIsNamed() {
        core.show("playback", """{"kind":"","message":""}""")
        open()
        compose.await("Recently played")
        core.show("playback", """{"kind":"song","id":"tide-1","message":"Antenna Hill was skipped, because the server does not convert music."}""")
        compose.await("Antenna Hill was skipped, because the server does not convert music.")
    }

    @Test
    fun theNextAccountSeesNothingOfTheFirst() {
        open()
        compose.pressTab("Playlists")
        compose.press("Sunday, slowly")
        compose.await("5 songs")
        compose.awaitPictures(app.grethe.covers)
        val covers = app.grethe.covers
        assertTrue(covers.kept > 0)
        core.show("session", session(PUBLIC_SERVER))
        compose.await("Sign in")
        core.serve("library.playlists") { SampleLibrary.list(emptyList()) }
        core.show("session", session(PUBLIC_SERVER, GRETHE.replace("user_1", "user_2").replace("Grethe", "Bo")))
        compose.await("Recently played")
        compose.onNodeWithText("Home").assertIsSelected()
        assertTrue(compose.onAllNodesWithText("Sunday, slowly").fetchSemanticsNodes().isEmpty())
        assertTrue(app.grethe.covers !== covers)
    }
}
