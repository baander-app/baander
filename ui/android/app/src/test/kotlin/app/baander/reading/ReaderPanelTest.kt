package app.baander.reading

import android.view.KeyEvent
import androidx.activity.ComponentActivity
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasScrollToIndexAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.isSelected
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onFirst
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performScrollToIndex
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.unit.dp
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.hold
import app.baander.press
import app.baander.pressKey
import app.baander.putCameraAtTheLeft
import app.baander.readOn
import app.baander.readingOrder
import app.baander.turnOnScreenReader
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** The bookmarks and the small pages of an open issue, the way back after a jump, and how the pages look. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReaderPanelTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core
    private val reading = SampleReading(core).also { it.into(app) }

    private fun open(shown: String = "Page 12 of 64", title: String = "Harbour Weekly") {
        compose.activity.turnOnScreenReader()
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.press("Reading")
        compose.press(title)
        awaitPages(shown)
    }

    /** Opens a comic that is read from right to left. */
    private fun openTale(shown: String = "Page 12 of 64, bookmarked") {
        reading.addTales()
        open(shown, "Sample Tales")
    }

    private fun count(matcher: SemanticsMatcher) = compose.onAllNodes(matcher).fetchSemanticsNodes().size
    private fun isThere(label: String) = count(hasContentDescription(label)) > 0
    private fun awaitPages(shown: String) = compose.waitUntil(shown, 10_000) { isThere(shown) }
    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun tab(name: String) = compose.onNode(hasText(name) and isSelectable())
    private fun views() = core.calls.filter { it.startsWith("reading.setView ") }.map { it.substringAfter(' ') }

    /** The issue of the reader that is open. */
    private fun openIssue() = core.following.last { it.startsWith("reading.reader ") }.substringAfter("\"issueId\":\"").substringBefore('"')

    @Test
    fun aPressSetsTheBookmarkOfTheShownPageAndAnotherOneRemovesIt() {
        open()
        compose.press("Bookmark page 12")
        assertEquals("""{"issueId":"harbour-53","page":12}""", core.last("reading.setBookmark"))
        awaitPages("Page 12 of 64, bookmarked")

        compose.press("Remove the bookmark of page 12")
        assertEquals("""{"issueId":"harbour-53","page":12,"note":""}""", core.last("reading.removeMark"))
        awaitPages("Page 12 of 64")
        compose.await("The bookmark of page 12 was removed")
        compose.press("Undo")
        awaitPages("Page 12 of 64, bookmarked")
    }

    @Test
    fun aRefusedBookmarkSaysWhy() {
        reading.refusal = "This issue has too many bookmarks."
        open()
        compose.press("Bookmark page 12")
        compose.await("This issue has too many bookmarks.")
        assertFalse(isThere("Page 12 of 64, bookmarked"))
    }

    @Test
    fun theOfferLeadsToANoteThatStaysTypedUntilTheServerHasIt() {
        open()
        compose.press("Bookmark page 12")
        compose.press("Add a note")
        compose.onNode(isDialog()).assertExists()
        compose.onNodeWithText("Page 12").assertIsDisplayed()
        val field = compose.onNodeWithContentDescription("Note")
        field.assertIsFocused()
        field.performTextInput("Tell Ghita\nabout this")
        reading.refusal = "The note could not be saved. Try again."
        compose.press("Save")
        compose.await("The note could not be saved. Try again.")
        field.assertTextContains("Tell Ghita\nabout this")

        reading.refusal = null
        compose.press("Save")
        compose.awaitGone("Save")
        assertEquals("""{"issueId":"harbour-53","page":12,"note":"Tell Ghita\nabout this"}""", core.last("reading.setBookmark"))
    }

    @Test
    fun cancelAndBackLeaveANoteAsItWas() {
        open()
        compose.press("Pages and bookmarks")
        tab("Bookmarks").performClick()
        for (leave in listOf({ compose.press("Cancel") }, { compose.pressKey(KeyEvent.KEYCODE_ESCAPE) })) {
            compose.hold("Bookmark, page 48, ${SampleReading.NOTE}")
            compose.press("Edit the note")
            val field = compose.onNodeWithContentDescription("Note")
            field.assertTextContains(SampleReading.NOTE)
            field.performTextClearance()
            leave()
            compose.awaitGone("Save")
            // What was typed stays here, and the server has the note as it was.
            compose.hold("Bookmark, page 48, ${SampleReading.NOTE}")
            compose.press("Edit the note")
            compose.press("Discard them")
            compose.press("Cancel")
            compose.awaitGone("Save")
        }
        assertEquals(null, core.last("reading.setBookmark"))
        assertTrue("The panel is still open.", isThere("Bookmark, page 48, ${SampleReading.NOTE}"))
    }

    @Test
    fun aBookmarkWithoutANoteShowsItsPageWhichIsAskedForWhileItIsInSight() {
        open()
        compose.press("Pages and bookmarks")
        tab("Bookmarks").performClick()
        compose.waitUntil(10_000) { core.last("reading.marksSight") == """{"first":0,"last":1}""" }
        val rows = listOf("Bookmark, page 9", "Bookmark, page 48, ${SampleReading.NOTE}").map { compose.onNodeWithContentDescription(it).getUnclippedBoundsInRoot() }
        // 32 dp wide and as high as the page, with the edges of the row.
        assertTrue("$rows", rows[0].bottom - rows[0].top > 56.dp && rows[0].bottom - rows[0].top < 60.dp)
        compose.press("Close")
        compose.waitUntil(10_000) { core.last("reading.marksSight") == "{}" }
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun theTwoPagesOfAPairStandBesideEachOtherInTheOverview() {
        open("Pages 12 and 13 of 64")
        compose.press("Pages")
        compose.waitUntil(10_000) { core.last("reading.overviewSight") != null }
        fun tile(page: Int) = compose.onNodeWithContentDescription("Page $page").getUnclippedBoundsInRoot()
        assertEquals(tile(12).top, tile(13).top)
        assertTrue(tile(12).right < tile(13).left)
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(0)
        compose.waitUntil("the first pages", 10_000) { isThere("Page 1") }
        assertEquals("The cover stands alone, where the second page of a pair does.", tile(3).left, tile(1).left)
        compose.waitForIdle()
        assertTrue("An empty place is no page: ${core.last("reading.overviewSight")}", core.last("reading.overviewSight")!!.startsWith("""{"first":1,"""))
    }

    @Test
    fun aBookmarkOpensItsPageAndOnAPhoneThePanelMakesRoomForIt() {
        open()
        compose.press("Pages and bookmarks")
        tab("Pages").assertIsSelected()
        tab("Bookmarks").performClick()
        compose.press("Bookmark, page 48, ${SampleReading.NOTE}")
        awaitPages("Page 48 of 64, bookmarked")
        assertEquals("""{"page":48}""", core.last("reading.goTo"))
        assertEquals("Nothing of the panel is left.", 0, count(hasText("Bookmarks") and isSelectable()))

        // It opens where it was last.
        assertEquals(listOf("""{"panel":"bookmarks"}"""), views())
        compose.press("Pages and bookmarks")
        tab("Bookmarks").assertIsSelected()
        compose.onNodeWithContentDescription("Bookmark, page 48, ${SampleReading.NOTE}").assertIsSelected()
    }

    @Test
    fun aBookmarkThatIsRemovedInThePanelComesBackWithItsNote() {
        open()
        compose.press("Pages and bookmarks")
        tab("Bookmarks").performClick()
        // A screen reader offers the menu as an action of the row.
        val hold = compose.onNodeWithContentDescription("Bookmark, page 48, ${SampleReading.NOTE}")
        assertEquals("Open menu", hold.fetchSemanticsNode().config[SemanticsActions.OnLongClick].label)
        hold.performSemanticsAction(SemanticsActions.OnLongClick)
        compose.press("Remove the bookmark")
        compose.waitUntil(10_000) { !isThere("Bookmark, page 48, ${SampleReading.NOTE}") }
        compose.press("Undo")
        compose.waitUntil(10_000) { isThere("Bookmark, page 48, ${SampleReading.NOTE}") }
    }

    @Test
    fun anIssueWithoutBookmarksSaysHowToSetOne() {
        reading.bookmarks.clear()
        open()
        compose.press("Pages and bookmarks")
        tab("Bookmarks").performClick()
        compose.await(SampleReading.NO_MARKS)
    }

    @Test
    fun theSmallPagesOpenAroundTheShownOneAndOnlyThoseInSightAreAskedFor() {
        open()
        compose.press("Pages and bookmarks")
        compose.waitUntil(10_000) { core.last("reading.overviewSight") != null }
        compose.onNodeWithContentDescription("Page 12").assertIsDisplayed().assertIsSelected()
        val (first, last) = Regex("""\d+""").findAll(core.last("reading.overviewSight")!!).map { it.value.toInt() }.toList()
        assertTrue("$first to $last around 12", first in 3..11 && last in 13..22)
        val asked = core.calls.filter { it.startsWith("reading.picture ") && "240" in it }.map { it.substringAfter("\"page\":").substringBefore(',').toInt() }
        assertTrue("$asked", asked.isNotEmpty() && asked.all { it in 1..24 })

        val middle = compose.onNodeWithContentDescription("Page 12").fetchSemanticsNode().boundsInRoot.center.y / compose.density.density
        assertEquals("The shown page is in the middle.", 892f / 2, middle, 120f)
        compose.press("Page 14")
        awaitPages("Page 14 of 64")
        assertEquals("""{"page":14}""", core.last("reading.goTo"))
        compose.waitUntil("The core loads no more of them.", 10_000) { core.following.none { it.startsWith("reading.overview ") } }
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun besideThePagesTheSmallOnesFollowATurnUntilSomebodyScrollsThem() {
        open("Pages 12 and 13 of 64")
        compose.press("Pages and bookmarks")
        compose.waitUntil(10_000) { core.last("reading.resize") == """{"width":960.0,"height":800.0,"pixelRatio":1.0}""" }
        assertEquals("Both pages are in sight.", 2, count(isSelected() and hasContentDescription("Page 1", substring = true)))
        compose.onNodeWithContentDescription("Pages and bookmarks").assertIsOn()
        repeat(6) { compose.readOn() }
        awaitPages("Pages 24 and 25 of 64")
        compose.onNodeWithContentDescription("Page 24").assertIsDisplayed()

        compose.onAllNodes(hasScrollToIndexAction()).onFirst().performScrollToIndex(0)
        repeat(2) { compose.readOn() }
        awaitPages("Pages 28 and 29 of 64")
        compose.onNodeWithContentDescription("Page 1").assertIsDisplayed()
        assertFalse(isThere("Page 28"))

        // A press on the button that is on closes the panel, and one on the other changes what it shows.
        compose.press("Search this issue")
        tab("Search").assertIsSelected()
        compose.onNodeWithContentDescription("Pages and bookmarks").assertIsOff()
        compose.press("Pages and bookmarks")
        compose.press("Pages and bookmarks")
        assertEquals(0, count(hasText("Bookmarks") and isSelectable()))
    }

    @Test
    fun theCoreHearsWhenThePanelLiesOverThePages() {
        open()
        assertEquals(null, core.last("reading.cover"))
        compose.press("Pages and bookmarks")
        assertEquals("""{"covered":true}""", core.last("reading.cover"))
        compose.press("Page 14")
        awaitPages("Page 14 of 64")
        assertEquals("""{"covered":false}""", core.last("reading.cover"))
    }

    /** Whether the open panel takes room from the pages. One that lies over them takes none. */
    private fun isPanelBeside(shown: String = "Page 12 of 64", prepare: () -> Unit = {}): Boolean {
        open(shown)
        prepare()
        val before = core.last("reading.resize")
        compose.press("Pages and bookmarks")
        compose.onNodeWithText("Bookmarks").assertIsDisplayed()
        return core.last("reading.resize") != before
    }

    @Test
    @Config(qualifiers = "w880dp-h1000dp-mdpi")
    fun thePanelStandsBesidePagesThatKeepEnoughRoom() {
        assertTrue(isPanelBeside("Pages 12 and 13 of 64"))
        assertEquals("""{"width":560.0,"height":1000.0,"pixelRatio":1.0}""", core.last("reading.resize"))
    }

    @Test
    @Config(qualifiers = "w800dp-h1280dp-port-mdpi")
    fun onAnUprightTabletThePanelLiesOverThePages() = assertFalse(isPanelBeside())

    @Test
    @Config(qualifiers = "w892dp-h412dp-land-hdpi")
    fun onAPhoneHeldSidewaysTheCameraLeavesNoRoomBesideThePanel() =
        assertFalse(isPanelBeside("Pages 12 and 13 of 64") { compose.activity.putCameraAtTheLeft() })

    private fun placeOf(page: Int) = compose.onNodeWithContentDescription("Page $page").fetchSemanticsNode().boundsInRoot

    @Test
    fun fromRightToLeftTheSmallPagesBeginAtTheRight() {
        openTale()
        compose.press("Pages and bookmarks")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(0)
        assertTrue("in one line", placeOf(1).top == placeOf(3).top && placeOf(4).top >= placeOf(1).bottom)
        assertTrue("from the right", placeOf(1).left > placeOf(2).left && placeOf(2).left > placeOf(3).left && placeOf(4).left == placeOf(1).left)
        assertEquals((1..6).map { "Page $it" }, compose.readingOrder().filter { it.startsWith("Page ") }.take(6))
    }

    @Test
    fun fromLeftToRightTheyBeginAtTheLeft() {
        open()
        compose.press("Pages and bookmarks")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(0)
        assertTrue(placeOf(1).left < placeOf(2).left)
    }

    @Test
    fun thePanelOfAComicHasNoSearch() {
        openTale()
        compose.press("Pages and bookmarks")
        tab("Pages").assertIsSelected()
        assertEquals(0, count(hasText("Search") and isSelectable()))
        tab("Bookmarks").performClick()
        tab("Bookmarks").assertIsSelected()
        compose.await("Page 13")
    }

    @Test
    fun theDirectionIsChosenForTheTitleOfAComic() {
        openTale()
        compose.press("View")
        compose.onNodeWithText("Reading direction of this title").assertIsDisplayed()
        compose.onNodeWithText("Right to left").assertIsSelected()
        compose.press("Left to right")
        assertEquals("""{"direction":"leftToRight"}""", core.last("reading.setDirection"))
        compose.onNodeWithText("Left to right").assertIsSelected()
        assertEquals("It is no view of every issue.", emptyList<String>(), views())
        compose.pressKey(KeyEvent.KEYCODE_ESCAPE)
        compose.press("Pages and bookmarks")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(0)
        assertTrue("The pages stand turned at once.", placeOf(1).left < placeOf(2).left)
    }

    @Test
    fun aMagazineFromLeftToRightHasNoChoiceOfADirection() {
        open()
        compose.press("View")
        compose.onNodeWithText("Fit width").assertIsDisplayed()
        compose.onNodeWithText("Reading direction of this title").assertDoesNotExist()
    }

    @Test
    fun theOffersOfOtherIssuesNameAComicByItsNumber() {
        reading.addTales(page = 64)
        reading.bookmarks.clear()
        open("Page 64 of 64", "Sample Tales")
        compose.press("Next issue: No. 3, 2019")
        compose.waitUntil(10_000) { openIssue() == "tales-3" }
        awaitPages("Page 1 of 64")
        compose.onNodeWithText("Previous issue: No. 2, 2019").assertIsDisplayed()
    }

    @Test
    fun afterAJumpOnePressLeadsBack() {
        open()
        compose.readOn()
        awaitPages("Page 13 of 64")
        assertEquals(0, count(hasText("Back to page", substring = true)))
        compose.press("Pages and bookmarks")
        compose.onNode(hasScrollToIndexAction()).performScrollToIndex(59)
        compose.press("Page 60")
        awaitPages("Page 60 of 64")
        compose.readOn()
        compose.press("Back to page 13")
        assertEquals("{}", core.last("reading.goBack"))
        awaitPages("Page 13 of 64")
        assertEquals(0, count(hasText("Back to page", substring = true)))
    }

    @Test
    fun androidsBackLeavesThePanelAndTheIssueAndNoPage() {
        open()
        compose.press("Pages and bookmarks")
        compose.press("Page 14")
        compose.press("Pages and bookmarks")
        back()
        awaitPages("Page 14 of 64")
        compose.onNodeWithText("Back to page 12").assertIsDisplayed()
        back()
        compose.await("Continue reading")
        assertEquals(null, core.last("reading.goBack"))
    }

    @Test
    fun theNextIssueTakesThePlaceOfThisOne() {
        reading.pages["harbour-53"] = 63
        open("Page 63 of 64")
        assertEquals(0, count(hasText("Next issue", substring = true)))
        compose.readOn()
        compose.press("Next issue: 7 January 2027")
        compose.waitUntil(10_000) { openIssue() == "harbour-1" }
        awaitPages("Page 1 of 64")
        compose.waitUntil("The issue before is closed.", 10_000) { core.following.count { it.startsWith("reading.reader ") } == 1 }
        // The one before that has begun nowhere, so both ways lead to a first page.
        compose.press("Previous issue: 31 December 2026")
        awaitPages("Page 63 of 64")
        back()
        compose.await("Continue reading")
    }

    @Test
    fun theLastPageBringsTheControlsBack() {
        reading.pages["harbour-53"] = 63
        compose.setContent { app.Content() }
        compose.press("Reading")
        compose.press("Harbour Weekly")
        awaitPages("Page 63 of 64")
        compose.mainClock.advanceTimeBy(4_000)
        compose.waitForIdle()
        assertFalse(isThere("Next page"))
        compose.pressKey(KeyEvent.KEYCODE_DPAD_RIGHT)
        compose.await("Next issue: 7 January 2027")
    }

    @Test
    fun theLookOfThePagesIsChosenInASheetThatStaysOpen() {
        open()
        compose.press("View")
        compose.onNodeWithText("Two where they fit").assertIsSelected()
        for (choice in listOf("Two pages", "Fit width", "Inverted, photos too")) compose.press(choice)
        assertEquals(listOf("""{"layout":"two"}""", """{"fit":"width"}""", """{"paper":"inverted"}"""), views())
        for (choice in listOf("Two pages", "Fit width", "Inverted, photos too")) compose.onNodeWithText(choice).assertIsSelected()
        compose.press("Move pairs by one page")
        compose.pressKey(KeyEvent.KEYCODE_ESCAPE)
        awaitPages("Pages 11 and 12 of 64")
    }
}
