package app.baander.reading

import androidx.activity.ComponentActivity
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.longClick
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import app.baander.SampleLibrary
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.hold
import app.baander.press
import app.baander.pressTab
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The way to an issue of a magazine, and what is done with it. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReadingFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core
    private val reading = SampleReading(core).also { it.into(app) }

    private fun open(isReading: Boolean = true) {
        compose.setContent { app.Content() }
        compose.await("Recently played")
        if (isReading) compose.press("Reading")
    }

    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun count(matcher: SemanticsMatcher) = compose.onAllNodes(matcher).fetchSemanticsNodes().size
    private fun words() = listOf("Music", "Movies", "TV", "Radio", "Reading", "Search").filter { count(hasText(it) and isSelectable()) > 0 }

    /** The issue of the reader that is open. */
    private fun openIssue() = core.following.lastOrNull { it.startsWith("reading.reader ") }?.substringAfter("\"issueId\":\"")?.substringBefore('"')

    @Test
    fun readingIsThereWhileTheAccountCanSeeALibraryOfPublications() {
        core.show("library.mediaTypes", """{"value":{"types":["music","movies","tv"],"filled":["music"]}}""")
        open(isReading = false)
        assertEquals(listOf("Music", "Radio", "Search"), words())
        core.show("library.mediaTypes", """{"value":{"types":["music","movies","tv","ebooks"],"filled":["music","ebooks"]}}""")
        compose.waitUntil(10_000) { "Reading" in words() }
        assertEquals(listOf("Music", "Radio", "Reading", "Search"), words())

        compose.press("Reading")
        compose.await("Continue reading")
        core.show("library.mediaTypes", """{"value":{"types":["music","movies","tv"],"filled":["music"]}}""")
        compose.await("Recently played")
    }

    @Test
    fun theStartPageGoesOnWithWhatWasBegunAndLeadsToAllTitles() {
        open()
        compose.await("Page 12 of 64")
        // Its name says already all that is known of this one.
        assertEquals(1, count(hasText("Page 3 of 64")))
        compose.onNodeWithText("Page 12 of 64").performClick()
        compose.waitUntil(10_000) { openIssue() == "harbour-53" }
        back()
        compose.await("Titles")

        compose.press("Titles")
        compose.await("4 unread")
        compose.onNode(hasText("All titles") and isSelectable()).assertIsDisplayed()
    }

    @Test
    fun aTitleHasItsIssuesByYearAndAnIssueItsDetails() {
        open()
        compose.pressTab("All titles")
        compose.press("Harbour Weekly")
        compose.await("5 issues, 4 unread")
        compose.await("2027")
        compose.await("2026")
        compose.press("24 December 2026")
        compose.await("No. 52 · 64 pages")
        compose.onNodeWithText("Read").assertIsDisplayed()

        compose.press("Mark as unread")
        assertEquals("""{"issueId":"harbour-52","read":false}""", core.last("reading.setRead"))
        compose.awaitGone("Mark as unread")
        compose.press("Open")
        compose.waitUntil(10_000) { openIssue() == "harbour-52" }
        back()
        compose.press("All issues of this title")
        compose.await("5 issues, 5 unread")
    }

    @Test
    fun aTitleWithOneIssueLeadsToThatIssue() {
        open()
        compose.pressTab("All titles")
        compose.press("Garden Almanac")
        compose.await("64 pages · Page 3 of 64")
        compose.press("Continue")
        compose.waitUntil(10_000) { openIssue() == "garden" }
    }

    @Test
    fun holdingAnIssueMarksItAsReadOrLeadsToItsDetails() {
        open()
        compose.await("Continue reading")
        compose.hold("Harbour Weekly")
        for (entry in listOf("Continue", "Mark as read", "Mark as unread", "Details", "All issues")) compose.onNodeWithText(entry).assertIsDisplayed()
        compose.press("Mark as read")
        assertEquals("""{"issueId":"harbour-53","read":true}""", core.last("reading.setRead"))
        // An issue that was read is not one to go on with.
        compose.awaitGone("Page 12 of 64")

        compose.hold("Garden Almanac")
        compose.press("Details")
        compose.await("64 pages · Page 3 of 64")
        compose.hold("Garden Almanac")
        compose.await("Mark as read")
        compose.onNodeWithText("Details").assertDoesNotExist()
    }

    @Test
    fun aMarkThatTheServerRefusesIsTold() {
        core.refuse("reading.setRead", "Could not mark the issue as read. Try again.")
        open()
        compose.hold("Garden Almanac")
        compose.press("Mark as read")
        compose.await("Could not mark the issue as read. Try again.")
        compose.onNodeWithText("Page 3 of 64").assertIsDisplayed()
    }

    @Test
    fun furtherIssuesComeWhenSomebodyScrollsToThemAndStayForTheWayBack() {
        reading.serveManyIssues()
        open()
        compose.pressTab("All titles")
        compose.press("Harbour Weekly")
        compose.await("Issue 0")
        assertTrue(core.calls.none { it == "reading.issuesByYear more" })
        // Every issue has its place before it is there. The head and the year stand above them.
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(2 + 240)
        compose.await("Issue 240")
        assertEquals(2, core.calls.count { it == "reading.issuesByYear more" })

        compose.press("Issue 240")
        compose.await("Mark as unread")
        // The core begins with the first part for whoever comes back.
        reading.isWaitingForMore = true
        back()
        compose.onNodeWithText("Issue 240").assertIsDisplayed()
        reading.isWaitingForMore = false
        compose.waitForIdle()
        compose.onNodeWithText("Issue 240").assertIsDisplayed()
    }

    @Test
    fun aTitleWhoseIssuesCannotBeReadSaysSo() {
        core.serve("reading.issuesByYear") { """{"rows":[],"failure":{"message":"Issues could not be loaded.","code":"server_error"}}""" }
        open()
        compose.pressTab("All titles")
        compose.press("Harbour Weekly")
        compose.await("Issues could not be loaded.")
        compose.press("Try again")
        assertEquals("reading.issuesByYear retry", core.calls.last { it.endsWith("retry") })

        core.serve("reading.issuesByYear") { """{"rows":[],"total":0,"value":{"message":"This title has no issues."}}""" }
        core.changed()
        compose.await("This title has no issues.")
    }

    @Test
    fun anIssueThatIsGoneSaysSo() {
        core.serve("reading.issue") { """{"rows":[],"value":null,"failure":{"message":"This issue is no longer in your libraries.","code":"","status":404}}""" }
        open()
        compose.pressTab("All titles")
        compose.press("Garden Almanac")
        compose.await("This issue is no longer in your libraries.")
    }

    private fun openHarbour() {
        open()
        compose.pressTab("All titles")
        compose.press("Harbour Weekly")
        compose.await("5 issues, 4 unread")
    }

    /** The names of the issues from the top of the page on. */
    private fun shownIssues(issues: List<SampleReading.Issue> = reading.harbour) = issues.map { it.name }
        .mapNotNull { name -> compose.onAllNodes(hasText(name)).fetchSemanticsNodes().firstOrNull()?.let { name to it.positionInRoot } }
        .sortedWith(compareBy({ it.second.y }, { it.second.x })).map { it.first }

    @Test
    fun theOrderAndTheFilterOfTheIssuesHoldForEveryTitle() {
        openHarbour()
        assertEquals("7 January 2027", shownIssues().first())
        compose.press("Newest first")
        compose.press("Oldest first")
        assertEquals("""{"kind":"magazine","order":"oldest"}""", core.last("reading.setIssueView"))
        compose.waitUntil(10_000) { shownIssues().firstOrNull() == "10 December 2026" }

        compose.press("Unread only")
        assertEquals("""{"unread":true}""", core.last("reading.setIssueView"))
        compose.waitUntil(10_000) { "24 December 2026" !in shownIssues() }
        assertTrue(core.following.any { it.startsWith("reading.issuesByYear ") && """"order":"oldest","unread":true""" in it })
        assertEquals("One list at a time.", 1, core.following.count { it.startsWith("reading.issuesByYear ") })
    }

    @Test
    fun aComicBeginsWithTheFirstOneAndItsOrderIsNotThatOfTheMagazines() {
        reading.addTales()
        openHarbour()
        assertEquals("7 January 2027", shownIssues().first())
        back()
        compose.press("Sample Tales")
        compose.await("A Quiet Day")
        assertEquals(listOf(SampleReading.LATE_TALE, "No. 1, 2019"), shownIssues(reading.tales).take(2))
        compose.press("Oldest first")
        compose.press("Newest first")
        assertEquals("""{"kind":"comic","order":"newest"}""", core.last("reading.setIssueView"))
        compose.waitUntil(10_000) { shownIssues(reading.tales).firstOrNull() == "No. 3, 2019" }
        compose.press("Newest first")
        compose.press("Oldest first")
        compose.waitUntil(10_000) { shownIssues(reading.tales).firstOrNull() == SampleReading.LATE_TALE }

        back()
        compose.press("Harbour Weekly")
        compose.await("Newest first")
        assertEquals("The magazines keep theirs.", "7 January 2027", shownIssues().first())
    }

    @Test
    fun theFilterHoldsForComicsToo() {
        reading.addTales()
        openHarbour()
        compose.press("Unread only")
        assertEquals("""{"unread":true}""", core.last("reading.setIssueView"))
        back()
        compose.press("Sample Tales")
        compose.waitUntil(10_000) { core.following.any { it.startsWith("reading.issuesByYear ") && """"order":"oldest","unread":true""" in it } }
    }

    @Test
    fun aTitleWithoutUnreadIssuesLeadsToAllOfThem() {
        reading.unreadOnly = true
        reading.read += reading.harbour.map { it.id }
        open()
        compose.pressTab("All titles")
        compose.press("Harbour Weekly")
        compose.await("You have read all issues of this title.")
        compose.onNodeWithText("Mark all as read").assertDoesNotExist()
        compose.press("Show all issues")
        compose.await("24 December 2026")
    }

    @Test
    fun allIssuesAreReadOnlyAfterAYesAndComeBackWithUndo() {
        openHarbour()
        compose.press("Mark all as read")
        compose.await("Mark 4 issues as read?")
        compose.onNodeWithText("You lose your place in 1 of them.").assertIsDisplayed()
        compose.press("Cancel")
        assertEquals(null, core.last("reading.markAllRead"))

        compose.press("Mark all as read")
        compose.press("Mark as read")
        assertEquals("""{"publicationId":"harbour"}""", core.last("reading.markAllRead"))
        compose.await("4 issues were marked as read")
        compose.awaitGone("Mark all as read")
        compose.press("Undo")
        compose.await("4 issues are unread again")
        compose.await("5 issues, 4 unread")
    }

    @Test
    fun aLovedTitleStandsFirstOnTheStartPage() {
        openHarbour()
        compose.press("Favorite")
        assertEquals("""{"kind":"publication","publicId":"harbour","favorite":true}""", core.last("favorites.set"))
        compose.await("Added to Favorites.")
        compose.onNodeWithContentDescription("Favorite").assertIsOn()
        back()
        compose.pressTab("Home")
        compose.await("Titles")
        assertTrue(core.following.any { it.startsWith("reading.publications ") && """"lovedFirst":true""" in it })

        // The shelf of what somebody reads has an issue of that title too.
        compose.onAllNodes(hasText("4 unread")).onFirst().performTouchInput { longClick() }
        compose.press("Remove from favorites")
        assertEquals("""{"kind":"publication","publicId":"harbour","favorite":false}""", core.last("favorites.set"))
    }

    @Test
    fun aTitleWithOneIssueIsLovedFromTheMenuOfThatIssue() {
        open()
        compose.pressTab("All titles")
        compose.hold("Garden Almanac")
        compose.onNodeWithText("Mark as read").assertIsDisplayed()
        compose.press("Add to favorites")
        assertEquals("""{"kind":"publication","publicId":"garden","favorite":true}""", core.last("favorites.set"))
    }

    private fun bookmark(page: Int, issue: String, note: String = "") =
        compose.onNodeWithContentDescription("Harbour Weekly, $issue, page $page${if (note.isEmpty()) "" else ", $note"}")

    @Test
    fun theBookmarksOfAllIssuesOpenTheirPages() {
        open()
        compose.pressTab("Bookmarks")
        bookmark(48, "31 December 2026", SampleReading.NOTE).assertIsDisplayed()
        bookmark(7, "24 December 2026").performClick()
        compose.waitUntil(10_000) { openIssue() == "harbour-52" }
        assertTrue(""""page":7""" in core.following.last { it.startsWith("reading.reader ") })
        back()

        bookmark(7, "24 December 2026").performTouchInput { longClick() }
        compose.press("Details")
        compose.await("No. 52 · 64 pages")
    }

    @Test
    fun theBookmarksAreFoundByTheWordsOfTheirNotes() {
        open()
        compose.pressTab("Bookmarks")
        val field = compose.onNodeWithContentDescription("Passages and notes")
        field.performTextInput("ove about")
        compose.waitUntil(10_000) { compose.onAllNodes(hasText("Page 48")).fetchSemanticsNodes().isEmpty() }
        compose.await("Page 2")
        field.performTextInput(" zebras")
        compose.await("No bookmark has these words.")

        reading.bookmarks.clear()
        field.performTextClearance()
        compose.await("No bookmarks yet. Press Bookmark while you read a page.")
        field.assertDoesNotExist()
    }

    @Test
    fun aBookmarkOfAnyIssueIsRemovedOrGetsANote() {
        open()
        compose.pressTab("Bookmarks")
        bookmark(48, "31 December 2026", SampleReading.NOTE).performTouchInput { longClick() }
        compose.press("Remove the bookmark")
        assertEquals("""{"issueId":"harbour-53","page":48,"note":"${SampleReading.NOTE}"}""", core.last("reading.removeMark"))
        compose.waitUntil(10_000) { compose.onAllNodes(hasText("Page 48")).fetchSemanticsNodes().isEmpty() }
        compose.press("Undo")
        compose.await("Page 48")

        bookmark(9, "31 December 2026").performTouchInput { longClick() }
        compose.press("Add a note")
        compose.onNodeWithContentDescription("Note").performTextInput("For Preben")
        compose.press("Save")
        compose.await("The note was saved")
        bookmark(9, "31 December 2026", "For Preben").assertIsDisplayed()
    }

    @Test
    fun theDatesAreWrittenAsThisDeviceWritesThem() {
        open()
        compose.await("Continue reading")
        val asked = core.following.first { it.startsWith("reading.continueReading ") }
        assertTrue(asked, """"day":"MMMM d, y","month":"MMMM y","months":["January",""" in asked)
    }
}
