package app.baander.listening

import android.content.Intent
import androidx.activity.ComponentActivity
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.hasAnyDescendant
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isOn
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onLast
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performFirstLinkClick
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.core.perform
import app.baander.hold
import app.baander.playing.SamplePlaying
import app.baander.playing.SamplePlaying.showBook
import app.baander.playing.SamplePlaying.showDevices
import app.baander.playing.SamplePlaying.strip
import app.baander.press
import app.baander.pressTab
import app.baander.readingOrder
import app.baander.search.answerSearches
import kotlinx.coroutines.runBlocking
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.RuntimeEnvironment
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** The way to a book or an episode, and what is done with it. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ListeningFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core
    private val listening = SampleListening(core).also { it.into(app) }

    private fun open(kind: String? = null) {
        SampleLibrary.answerSearches(app)
        compose.setContent { app.Content() }
        compose.await("Recently played")
        if (kind != null) compose.press(kind)
    }

    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun count(matcher: SemanticsMatcher) = compose.onAllNodes(matcher).fetchSemanticsNodes().size
    private fun words() = listOf("Music", "Movies", "TV", "Radio", "Podcasts", "Audiobooks", "Reading", "Search").filter { count(hasText(it) and isSelectable()) > 0 }
    private fun showTypes(vararg types: String) =
        core.show("library.mediaTypes", """{"value":{"types":${SampleListening.ALL},"filled":[${types.joinToString { "\"$it\"" }}]}}""")

    private fun openLamp() {
        open("Audiobooks")
        compose.hold("The Lamp on Hollow Point")
        compose.press("Details")
        compose.await("The Second Keeper")
    }

    /** The core tells the player what "Ropes" is. */
    private fun showRopes(isPlaying: Boolean = true) = core.show(
        "playback",
        """{"kind":"spoken","episode":true,"id":"ropes","title":"Ropes","subtitle":"Harbour Talk","chapter":"A voice in the margins","chapterIndex":2,
            "chapterStart":734,"chapterLength":360,"playing":$isPlaying,"duration":2460,"canSkip":true,"canSeek":true}""",
    )

    @Test
    fun eachKindIsThereWhileTheAccountCanSeeALibraryOfIt() {
        showTypes("music")
        open()
        assertEquals(listOf("Music", "Radio", "Search"), words())
        showTypes("music", "podcasts")
        compose.waitUntil(10_000) { words() == listOf("Music", "Radio", "Podcasts", "Search") }
        showTypes("audiobooks")
        // What is left is where the app opens.
        compose.await("Continue listening")
        assertEquals(listOf("Radio", "Audiobooks", "Search"), words())
        compose.onNode(hasText("Audiobooks") and isSelectable()).assertIsSelected()

        showTypes()
        compose.await("Nothing to play yet")
        compose.await("podcasts, audiobooks, magazines, comics or books")
    }

    @Test
    fun aPressOnABegunBookGoesOnWithItAndThenLeadsToItsPage() {
        open("Audiobooks")
        compose.await("8 h 38 min left")
        compose.press("The Lamp on Hollow Point")
        assertEquals("""{"item":"lamp-1"}""", core.last("spoken.start"))

        core.showBook()
        compose.waitForIdle()
        // The strip of the player has the title too.
        compose.onAllNodes(hasText("The Lamp on Hollow Point")).onFirst().performClick()
        compose.await("The Second Keeper")
        assertEquals(1, core.calls.count { it.startsWith("spoken.start ") })
    }

    @Test
    fun aBookOpensAtTheChapterThatTheMemberStoppedInAndPlaysFromAnyOther() {
        openLamp()
        compose.onNodeWithText("The Keeper Takes Over the Lamp").assertIsSelected()
        compose.press("Fog")
        assertEquals("""{"item":"lamp-1","position":33010.0}""", core.last("spoken.start"))

        core.showBook(position = 34_000.0)
        compose.waitUntil { count(hasText("Fog") and SemanticsMatcher.expectValue(SemanticsProperties.Selected, true)) == 1 }
        compose.press("Pause")
        assertEquals("{}", core.last("playback.toggle"))
        core.showBook(isPlaying = false, position = 34_000.0)
        compose.press("Continue")
        assertEquals("""{"item":"lamp-1"}""", core.last("spoken.start"))
    }

    @Test
    fun aBookIsMarkedFromItsMenuAndFromItsDetails() {
        open("Audiobooks")
        compose.hold("The Lamp on Hollow Point")
        compose.onNodeWithText("Mark as not started").assertIsDisplayed()
        compose.press("Mark as finished")
        assertEquals("""{"audiobookId":"lamp-1","finished":true}""", core.last("audiobooks.setFinished"))
        // One that is finished is not one to go on with.
        compose.awaitGone("Continue listening")

        compose.pressTab("All audiobooks")
        compose.press("The Garden Under Glass")
        compose.await("Finished")
        compose.press("Details")
        compose.press("Mark as not started")
        assertEquals("""{"audiobookId":"garden","finished":false}""", core.last("audiobooks.setFinished"))
        compose.awaitGone("Finished")
    }

    @Test
    fun aMarkThatTheServerRefusesIsTold() {
        core.refuse("podcasts.setFinished", "Could not mark the episode. Try again.")
        open("Podcasts")
        compose.hold("Ropes")
        compose.press("Mark as finished")
        assertEquals("""{"episodeId":"ropes","finished":true}""", core.last("podcasts.setFinished"))
        compose.await("Could not mark the episode. Try again.")
    }

    @Test
    fun aBookStartsOnAnotherDevice() {
        core.showDevices()
        openLamp()
        compose.press("Details")
        compose.press("Play on…")
        compose.await("Study")
        // No TV plays books.
        compose.onNodeWithText("Living room TV").assertDoesNotExist()
        compose.press("This phone")
        assertEquals("""{"item":"lamp-1","device":"phone"}""", core.last("spoken.startOn"))

        back()
        compose.hold("The Lamp on Hollow Point")
        compose.press("Play on…")
        compose.press("Study")
        assertEquals("""{"item":"lamp-1","device":"study"}""", core.last("spoken.startOn"))
        assertEquals(null, core.last("spoken.start"))
    }

    @Test
    fun aBookIsOfferedToNoOtherDeviceWhenThereIsOnlyATv() {
        core.showDevices(devices = """${SamplePlaying.PHONE},"active":true},${SamplePlaying.TV},"active":false}""")
        openLamp()
        compose.press("Details")
        compose.await("Mark as finished")
        compose.onNodeWithText("Play on…").assertDoesNotExist()
        back()
        compose.hold("The Lamp on Hollow Point")
        compose.await("Mark as finished")
        compose.onNodeWithText("Play on…").assertDoesNotExist()
    }

    @Test
    fun allBooksAreSearchedAndSorted() {
        open("Audiobooks")
        compose.pressTab("All audiobooks")
        compose.onNodeWithContentDescription("Search audiobooks").performTextInput("lamp")
        compose.awaitGone("Tide Tables for Beginners")
        compose.onNodeWithText("The Lamp on Hollow Point").assertIsDisplayed()
        compose.onNodeWithContentDescription("Search audiobooks").performTextInput("zebra")
        compose.await("No audiobook has these words")
        compose.onNodeWithContentDescription("Search audiobooks").performTextClearance()
        compose.await("A Winter Without Boats")

        compose.press("Order: Title")
        compose.press("Author")
        compose.await("Order: Author")
        assertTrue(core.following.last { it.startsWith("audiobooks.books ") }, core.following.any { it.startsWith("audiobooks.books ") && """"sort":"author_asc"""" in it })
        compose.await("A Winter Without Boats")
    }

    @Test
    fun recentlyAddedLeadsToAllBooksTheNewestFirst() {
        open("Audiobooks")
        compose.press("Recently added")
        compose.await("Order: Recently added")
        compose.onNode(hasText("All audiobooks") and isSelectable()).assertIsSelected()
        // Whoever comes back finds the order that they chose.
        compose.pressTab("Authors")
        compose.await("Susse Wold")
        compose.pressTab("All audiobooks")
        compose.await("Order: Recently added")
    }

    @Test
    fun aBookLeadsToItsAuthorAndItsSeries() {
        openLamp()
        compose.press("Ellen Winther")
        compose.await("2 books")
        compose.await("The Keepers, book 2")
        back()
        compose.press("Details")
        compose.await("Read by Morten Grunwald")
        compose.press("The Keepers")
        compose.await("Ellen Winther · 2 books")
        compose.await("Book 2")
        compose.press("A Winter Without Boats")
        compose.await("This audiobook has no chapters.")
    }

    @Test
    fun authorsAndSeriesHaveSectionsOfTheirOwn() {
        open("Audiobooks")
        compose.pressTab("Authors")
        compose.onNodeWithContentDescription("Search authors").performTextInput("susse")
        compose.awaitGone("Erik Mørk")
        compose.press("Susse Wold")
        compose.await("How the Last Ferry")
        back()
        compose.pressTab("Series")
        compose.press("The Keepers")
        compose.await("Ellen Winther · 2 books")
    }

    @Test
    fun aBookThatIsGoneSaysSo() {
        core.serve("audiobooks.book") { """{"rows":[],"value":null,"failure":{"message":"This audiobook is no longer in your libraries.","code":"","status":404}}""" }
        open("Audiobooks")
        compose.pressTab("All audiobooks")
        compose.press("The Lamp on Hollow Point")
        compose.await("This audiobook is no longer in your libraries.")
        compose.press("Back")
        compose.await("Order: Title")
    }

    @Test
    fun anEpisodePlaysFromItsRowWhoseTextLeadsToItsPage() {
        showTypes("music", "podcasts")
        open("Podcasts")
        compose.await("Up next, 52 min")
        compose.onNode(hasScrollToIndexAction() and hasAnyDescendant(hasText("Newest episodes"))).performScrollToIndex(3)
        compose.press("Continue Ropes")
        assertEquals("""{"item":"ropes"}""", core.last("spoken.start"))
        showRopes()
        compose.press("Pause Ropes")
        assertEquals("{}", core.last("playback.toggle"))
        compose.press("Play The zipper")
        assertEquals("""{"item":"zipper"}""", core.last("spoken.start"))
        compose.press("The zipper")
        compose.await("This episode has no notes.")
        compose.press("Atlas of Small Inventions")
        compose.await("Words of a title")
    }

    @Test
    fun whatPlaysGoesOnWhenTheServerRefusesToGetAnEpisode() {
        core.showBook()
        core.refuse("spoken.start", "You have asked for many episodes. Try again in an hour.", "rate_limited", 429)
        open("Podcasts")
        compose.onNode(hasScrollToIndexAction() and hasAnyDescendant(hasText("Newest episodes"))).performScrollToIndex(3)
        compose.press("Play The zipper")
        compose.await("You have asked for many episodes. Try again in an hour.")
        compose.onNode(strip).assertTextContains("The Lamp on Hollow Point")
        assertEquals(null, core.last("playback.toggle"))
    }

    private fun openHarbourTalk() {
        open("Podcasts")
        compose.pressTab("All shows")
        compose.press("Harbour Talk")
        compose.await("Season 4")
    }

    @Test
    fun aShowKeepsTheOrderAndTheSpeedOfTheMember() {
        openHarbourTalk()
        compose.press("Newest first")
        compose.press("Oldest first")
        assertEquals("""{"showId":"harbour-talk","oldestFirst":true}""", core.last("podcasts.setOrder"))
        compose.awaitGone("Newest first")

        // The member's own default speed holds until the show has one.
        compose.press("Speed: 1.25×")
        compose.press("Faster")
        assertEquals("""{"showId":"harbour-talk","speed":1.3}""", core.last("podcasts.setSpeed"))
        compose.press("1.5×")
        assertEquals("""{"showId":"harbour-talk","speed":1.5}""", core.last("podcasts.setSpeed"))
        compose.press("Use the default speed, 1.25×")
        assertEquals("""{"showId":"harbour-talk"}""", core.last("podcasts.setSpeed"))
        compose.await("Speed: 1.25×")
    }

    @Test
    fun quickPressesOnFasterCountEach() {
        openHarbourTalk()
        // The server has yet to answer.
        core.isAnswering = false
        compose.press("Speed: 1.25×")
        repeat(5) { compose.onNodeWithContentDescription("Faster").performClick() }
        compose.waitUntil { core.calls.count { it.startsWith("podcasts.setSpeed") } == 5 }
        assertEquals("""{"showId":"harbour-talk","speed":1.5}""", core.last("podcasts.setSpeed"))
        compose.onNodeWithContentDescription("Slower").performClick()
        compose.await("Speed: 1.45×")

        core.isAnswering = true
        compose.waitForIdle()
        compose.onNodeWithText("Speed: 1.45×").assertExists()
        // Another device has chosen since.
        runBlocking { core.perform("podcasts.setSpeed", "showId" to "harbour-talk", "speed" to 2.0) }
        compose.await("Speed: 2×")
    }

    @Test
    fun aSpeedThatTheServerRefusesGoesBack() {
        core.refuse("podcasts.setSpeed", "Could not change the speed of the show. Try again.")
        openHarbourTalk()
        compose.press("Speed: 1.25×")
        compose.press("1.5×")
        compose.await("Could not change the speed of the show. Try again.")
        compose.await("Speed: 1.25×")
    }

    private val messages get() = compose.onNode(hasText("Tell me about new episodes") and hasClickAction())
    private fun askedFor(messages: Boolean) = """{"showId":"harbour-talk","notify":$messages}"""

    @Test
    fun aMemberTurnsTheMessagesAboutNewEpisodesOnAndOff() {
        openHarbourTalk()
        messages.assertIsOff().assertTextContains("The notifications are in the settings, under “Notifications”.")
        messages.performClick().assertIsOn()
        assertEquals(askedFor(true), core.last("podcasts.setMessages"))

        // It belongs to this show, and is there for whoever comes back.
        back()
        compose.press("Atlas of Small Inventions")
        compose.await("Not reached since")
        messages.assertIsOff()
        back()
        compose.press("Harbour Talk")
        compose.await("Season 4")
        messages.assertIsOn().performClick().assertIsOff()
        assertEquals(askedFor(false), core.last("podcasts.setMessages"))
    }

    @Test
    fun theMessagesEndAsTheLastOfQuickPressesLeftThem() {
        openHarbourTalk()
        // The server has yet to answer.
        core.isAnswering = false
        messages.performClick().assertIsOn()
        messages.performClick().assertIsOff()
        assertEquals(listOf(true, false).map { "podcasts.setMessages ${askedFor(it)}" }, core.calls.filter { it.startsWith("podcasts.setMessages") })
        core.isAnswering = true
        compose.waitForIdle()
        messages.assertIsOff()
        assertFalse(listening.hasMessages("harbour-talk"))

        // Another device has turned them on since.
        runBlocking { core.perform("podcasts.setMessages", "showId" to "harbour-talk", "notify" to true) }
        compose.waitUntil { count(hasText("Tell me about new episodes") and isOn()) == 1 }
    }

    @Test
    fun messagesThatTheServerRefusesGoBack() {
        core.refuse("podcasts.setMessages", "Could not change the notifications of the show. Try again.")
        openHarbourTalk()
        core.isAnswering = false
        messages.performClick().assertIsOn()
        core.isAnswering = true
        compose.await("Could not change the notifications of the show. Try again.")
        messages.assertIsOff()
    }

    @Test
    fun aScreenReaderHearsTheSwitchOfTheMessagesBetweenTheSpeedAndTheEpisodes() {
        openHarbourTalk()
        messages.assert(SemanticsMatcher.expectValue(SemanticsProperties.Role, Role.Switch))
        val order = compose.readingOrder()
        val places = listOf("Newest first", "Speed: 1.25×", "Tell me about new episodes", "Season 4").map { words -> order.indexOfFirst { it.startsWith(words) } }
        assertEquals("$order", places.sorted(), places)
        assertTrue("$order", -1 !in places)
    }

    @Test
    fun theEpisodesOfAShowAreSearchedByTheirTitles() {
        openHarbourTalk()
        compose.onNodeWithContentDescription("Words of a title").performTextInput("fog")
        compose.awaitGone("Season 4")
        compose.onNodeWithText("Fog").assertIsDisplayed()
        compose.onNodeWithContentDescription("Words of a title").performTextInput("zebra")
        compose.await("No episode has these words in its title.")
        compose.onNodeWithContentDescription("Words of a title").performTextClearance()
        compose.await("Season 4")
    }

    @Test
    fun furtherEpisodesComeWhenSomebodyScrollsToThem() {
        listening.serveManyEpisodes()
        openHarbourTalk()
        compose.await("Episode 0")
        assertTrue(core.calls.none { it == "podcasts.episodesBySeason more" })
        // The head and the season stand above them.
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(2 + 240)
        compose.await("Episode 240")
        assertEquals(2, core.calls.count { it == "podcasts.episodesBySeason more" })
    }

    @Test
    fun aLongShowIsReadAgainAsFarAsItWasSeen() {
        listening.serveManyEpisodes()
        core.serve("podcasts.episode") { SampleLibrary.value("""{"publicId":"many-240","title":"Low water","show":{"publicId":"harbour-talk","title":"Harbour Talk"}}""") }
        openHarbourTalk()
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(2 + 240)
        compose.press("Episode 240")
        compose.await("Low water")
        // The core begins with the first part for whoever comes back, and somebody has corrected the titles meanwhile.
        listening.serveManyEpisodes("Corrected")
        back()
        compose.await("Corrected 240")
        compose.onNodeWithText("Corrected 240").assertIsDisplayed()
    }

    @Test
    fun onlyAnAddressInTheNotesIsALink() {
        openHarbourTalk()
        compose.press("Ropes")
        compose.await("<b>somebody</b>")
        val notes = compose.onNode(hasText("<b>somebody</b>", substring = true)).performScrollTo()
        notes.performFirstLinkClick()
        val asked = shadowOf(RuntimeEnvironment.getApplication()).nextStartedActivity ?: shadowOf(compose.activity).nextStartedActivity
        assertEquals(Intent.ACTION_VIEW to SampleListening.LINK, asked.action to asked.dataString)
        assertEquals(1, notes.fetchSemanticsNode().config.getOrNull(SemanticsProperties.Text).orEmpty().sumOf { it.getLinkAnnotations(0, it.length).size })
    }

    @Test
    fun aLinkThatNoAppOpensIsTold() {
        shadowOf(RuntimeEnvironment.getApplication()).checkActivities(true)
        openHarbourTalk()
        compose.press("Ropes")
        compose.await("<b>somebody</b>")
        compose.onNode(hasText("<b>somebody</b>", substring = true)).performScrollTo().performFirstLinkClick()
        compose.await("No app on this device can open the link.")
    }

    @Test
    fun whatPlaysLeadsToItsPage() {
        core.showBook()
        open()
        compose.onNode(strip).performClick()
        compose.waitForIdle()
        compose.press("Show the audiobook")
        compose.await("8 h 38 min left")
        assertEquals("The player makes way.", 0, count(hasContentDescription("Close")))

        showRopes()
        compose.onNode(strip).performClick()
        compose.waitForIdle()
        compose.press("Show the episode")
        compose.await("21 December 2026")
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun theConsoleOfATabletLeadsToWhatPlaysToo() {
        showRopes()
        open()
        compose.press("Show the episode")
        compose.await("21 December 2026")
        compose.onAllNodes(hasText("A voice in the margins")).onLast().assertIsDisplayed()
    }

    @Test
    fun theSearchFindsBooksAuthorsAndEpisodes() {
        showTypes("music", "podcasts", "audiobooks")
        open("Search")
        compose.onNodeWithContentDescription("Search your library").performTextInput("wint")
        compose.await("Podcast episodes")
        compose.await("Showing 1 of 40 episodes.")
        compose.onNodeWithText("A Winter Without Boats").assertIsDisplayed()
        compose.press("2 books")
        compose.await("The Keepers, book 1")
        back()
        compose.press("The winter that the bay froze")
        compose.await("This episode has no notes.")
        back()
        compose.onNodeWithContentDescription("Search your library").performTextClearance()
        compose.onNodeWithContentDescription("Search your library").performTextInput("harbour t")
        compose.press("Harbour Talk")
        compose.await("Season 4")
    }

    @Test
    fun aSearchThatFindsNothingSaysSoOnce() {
        showTypes("music", "podcasts", "audiobooks")
        open("Search")
        compose.onNodeWithContentDescription("Search your library").performTextInput("zebra")
        compose.await("Nothing in your library matches “zebra”.")
        core.serve("search.audiobooks") { """{"rows":[],"failure":{"message":"Audiobooks could not be searched.","code":"server_error"}}""" }
        core.changed()
        compose.await("Audiobooks could not be searched.")
        compose.onAllNodes(hasText("Audiobooks")).onFirst().assertIsDisplayed()
    }

    @Test
    fun theDatesOfEpisodesAreWrittenAsThisDeviceWritesThem() {
        open("Podcasts")
        compose.await("Newest episodes")
        for (name in listOf("podcasts.continueListening", "podcasts.episodes")) {
            val asked = core.following.first { it.startsWith("$name ") }
            assertTrue(asked, """"shortMonths":["Jan",""" in asked)
        }
    }
}
