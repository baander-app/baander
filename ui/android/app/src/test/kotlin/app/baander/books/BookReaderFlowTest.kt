package app.baander.books

import android.content.ClipboardManager
import android.content.Intent
import android.graphics.Rect
import android.view.KeyEvent
import android.view.View
import android.view.ViewGroup
import androidx.activity.ComponentActivity
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.size
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.MotionDurationScale
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.click
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isDialog
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performMouseInput
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.DpSize
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.height
import androidx.core.view.children
import androidx.lifecycle.Lifecycle
import app.baander.Page
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.barWith
import app.baander.languageOf
import app.baander.openSearch
import app.baander.playing.SamplePlaying.showSong
import app.baander.press
import app.baander.pressKey
import app.baander.raiseKeyboard
import app.baander.readOn
import app.baander.readingOrder
import app.baander.takes
import app.baander.turnOnScreenReader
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

/** What a person does with an open book, and what the client core and the engine hear of it. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class BookReaderFlowTest {
    /** 0 is what Android's "Remove animations" sets. */
    private val motion = object : MotionDurationScale {
        override var scaleFactor by mutableFloatStateOf(1f)
    }

    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>(motion)

    private val app = TestApp()
    private val core = app.core
    private val books = SampleBooks(core).also { it.into(app) }

    private var textSize by mutableFloatStateOf(1f)

    /** The controls stay while a screen reader is on. */
    private fun open(shown: String = HERE, withControls: Boolean = true, title: String = "The Lighthouse Keeper") {
        if (withControls) compose.activity.turnOnScreenReader()
        compose.setContent {
            CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, textSize)) { books.Content(app) }
        }
        compose.await("Recently played")
        compose.press("Reading")
        compose.press(title)
        if (shown.isNotEmpty()) awaitPages(shown)
    }

    private fun isThere(label: String) = compose.onAllNodes(hasContentDescription(label)).fetchSemanticsNodes().isNotEmpty()
    private fun awaitPages(shown: String) = compose.waitUntil(shown, 10_000) { isThere(shown) }
    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun tab(name: String) = compose.onNode(hasText(name) and isSelectable())
    private fun chapter(name: String) = compose.onNode(hasText(name) and hasClickAction())
    private fun hasPanel() = compose.onAllNodes(hasText("Contents") and isSelectable()).fetchSemanticsNodes().isNotEmpty()
    private fun opened() = core.following.last { it.startsWith("books.reader ") }
    private fun model() = app.grethe.bookReader(Page.BookReader("keeper"), hasReadOn = false, textSize = 100)
    private fun hear(event: String) = compose.runOnUiThread { model().hear(event, books.engine) }.also { compose.waitForIdle() }

    @Test
    fun aBookOpensWhereItWasLeftAndTheEngineGetsWhatTheCoreAsksOfIt() {
        open()
        assertEquals(
            """books.reader {"bookId":"keeper","address":"https://book.invalid/files/","simpleFont":"Geist, sans-serif",""" +
                """"typefaces":{"serif":"\"Literata Variable\"","readable":"\"Atkinson Hyperlegible Next Variable\""},"enlarges":true,"systemTextSize":100}""",
            opened(),
        )
        assertEquals("""{"event":{"type":"ready"}}""", core.last("books.hear"))
        assertEquals(listOf("""{"type":"open","title":"The Lighthouse Keeper"}"""), books.sent)
        compose.onNodeWithText("The Road North").assertIsDisplayed()
        compose.onNodeWithText("30\u00a0%").assertIsDisplayed()
        compose.onNodeWithText("12 minutes left in this chapter").assertIsDisplayed()
    }

    @Test
    fun theTextFollowsTheSizeOfTheDeviceAlsoInAnOpenBook() {
        textSize = 1.3f
        open()
        assertTrue(opened(), """"systemTextSize":130""" in opened())
        val opened = core.following.count { it.startsWith("books.reader ") }
        compose.runOnUiThread { textSize = 1.8f }
        compose.waitForIdle()
        assertEquals("""{"size":180}""", core.last("books.setSystemTextSize"))
        assertEquals("The book stays open.", opened, core.following.count { it.startsWith("books.reader ") })
    }

    @Test
    fun aScreenReaderHearsOfATurnThatKeepsTheChapterAndThePercent() {
        open()
        fun said() = compose.onNode(hasContentDescription(HERE, substring = true) and SemanticsMatcher.keyIsDefined(SemanticsProperties.LiveRegion))
            .fetchSemanticsNode().config[SemanticsProperties.ContentDescription].single()
        val said = mutableListOf(said())
        repeat(3) {
            books.turnWithinAPercent()
            compose.waitForIdle()
            said += said()
        }
        assertTrue("$said", said.zipWithNext().all { (one, next) -> one != next })
        assertEquals("What it hears is the same each time.", setOf(HERE), said.map { it.trimEnd('\u200B') }.toSet())
    }

    @Test
    fun aFingerOnAHandleAtTheEdgeDoesNotGoBack() {
        open()
        fun kept() = compose.activity.window.decorView.gesturesKeptFromAndroid()
        assertEquals(emptyList<Rect>(), kept())
        books.select("Nobody on the quay")
        compose.waitUntil(10_000) { isThere("Copy") }
        val kept = kept()
        assertEquals(setOf(0 to compose.activity.window.decorView.width), kept.map { it.left to it.right }.toSet())
        assertTrue("Android takes 200 dp at most: $kept", kept.sumOf { it.height() } <= 200 * compose.activity.resources.displayMetrics.density)
        back()
        compose.waitUntil(10_000) { kept().isEmpty() }
    }

    private fun View.gesturesKeptFromAndroid(): List<Rect> =
        systemGestureExclusionRects + ((this as? ViewGroup)?.children?.toList()?.flatMap { it.gesturesKeptFromAndroid() }.orEmpty())

    @Test
    fun pagesStandStillWhileAndroidHasNoAnimations() {
        motion.scaleFactor = 0f
        open()
        assertEquals(true, books.isStill)
        compose.runOnUiThread { motion.scaleFactor = 1f }
        compose.waitForIdle()
        assertEquals("The setting counts at once.", false, books.isStill)
    }

    @Test
    fun keysGoToThePagesAndTheSpaceBarReadsOn() {
        core.showSong()
        open()
        val keys = mapOf(
            KeyEvent.KEYCODE_DPAD_RIGHT to "right", KeyEvent.KEYCODE_DPAD_LEFT to "left", KeyEvent.KEYCODE_SPACE to "pageDown", KeyEvent.KEYCODE_PAGE_UP to "pageUp",
            KeyEvent.KEYCODE_MOVE_END to "end", KeyEvent.KEYCODE_PLUS to "zoomIn", KeyEvent.KEYCODE_MINUS to "zoomOut", KeyEvent.KEYCODE_0 to "zoomReset",
            KeyEvent.KEYCODE_ENTER to "enter",
        )
        for ((key, name) in keys) {
            compose.pressKey(key)
            assertEquals("""{"key":"$name"}""", core.last("books.press"))
        }
        assertFalse("The space bar does not pause the music.", app.grethe.takes(KeyEvent(KeyEvent.ACTION_DOWN, KeyEvent.KEYCODE_SPACE), null))
        compose.onNode(hasText("keeper", substring = true) and SemanticsMatcher.keyIsDefined(SemanticsProperties.LiveRegion)).assertExists()

        compose.pressKey(KeyEvent.KEYCODE_DPAD_RIGHT, isShift = true)
        assertEquals("With a word cursor Shift selects.", """{"key":"right","extends":true}""", core.last("books.press"))
    }

    @Test
    fun theLettersOfTheReaderWorkAsInAMagazine() {
        open()
        compose.pressKey(KeyEvent.KEYCODE_B)
        awaitPages("$HERE, bookmarked")
        compose.pressKey(KeyEvent.KEYCODE_O)
        tab("Contents").assertIsSelected()
        compose.press("The Bridge")
        awaitPages("The Bridge, 50\u00a0%")
        compose.pressKey(KeyEvent.KEYCODE_DEL)
        awaitPages("$HERE, bookmarked")
    }

    @Test
    fun aChapterOpensAndOnAPhoneThePanelMakesRoomForIt() {
        open()
        compose.press("Contents and bookmarks")
        assertEquals("""{"covered":true}""", core.last("books.cover"))
        chapter("The Road North").assertIsSelected()
        chapter("Part Two").assertDoesNotExist()
        compose.press("A Letter from the Office")
        awaitPages("A Letter from the Office, 70\u00a0%")
        assertEquals("""{"place":{"section":1,"character":28000}}""", core.last("books.goTo"))
        assertFalse(hasPanel())
        assertEquals("""{"covered":false}""", core.last("books.cover"))
        compose.press("Back to $HERE")
        awaitPages(HERE)
    }

    @Test
    fun theContentsSayWhatTheSharesBehindTheChaptersMean() {
        open()
        compose.press("Contents and bookmarks")
        val head = compose.onNodeWithText("Begins at").getUnclippedBoundsInRoot()
        val row = chapter("The Road North").getUnclippedBoundsInRoot()
        val share = compose.onNodeWithText("20\u00a0%", useUnmergedTree = true).getUnclippedBoundsInRoot()
        assertEquals(share.right, head.right)
        assertTrue("$head above $row", head.bottom <= row.top)
    }

    @Test
    fun aBookOfPicturesAloneHasNoSearch() {
        books.hasWords = false
        open()
        compose.runOnIdle { compose.activity.window.decorView.dispatchKeyEvent(KeyEvent(0, 0, KeyEvent.ACTION_DOWN, KeyEvent.KEYCODE_F, 0, KeyEvent.META_CTRL_ON or KeyEvent.META_CTRL_LEFT_ON)) }
        compose.waitForIdle()
        assertFalse(hasPanel())
        compose.press("Contents and bookmarks")
        tab("Contents").assertIsSelected()
        tab("Search").assertDoesNotExist()
        compose.press("Close")
        compose.press("View")
        compose.onNodeWithText("Help").performScrollTo()
        compose.press("Help")
        assertEquals("""{"kind":"pictureBook","twoPages":false}""", core.last("reader.gestures"))
    }

    @Test
    fun theWordsAtABookmarkStandInThePanelUntilItHasANote() {
        books.pages["keeper"] = 9
        open("The Road North, 22\u00a0%, bookmarked")
        compose.press("Contents and bookmarks")
        tab("Bookmarks").performClick()
        val words = "There were nine letters on the table."
        compose.await(words)
        // The page below the panel has them, too.
        val row = compose.onNode(hasText(words, substring = true) and hasClickAction())
        assertEquals("en", row.fetchSemanticsNode().languageOf(words))
        row.assertHeightIsAtLeast(60.dp)
        books.marks.first { it.page == 9 }.note = "For Bodil"
        core.changed()
        compose.await("Bookmark, The Road North, 22\u00a0%, For Bodil")
        row.assertDoesNotExist()
    }

    @Test
    @Config(qualifiers = "w1100dp-h800dp-land-mdpi")
    fun aMouseNearTheCornerOfAPageOfABookIsToldByItsPlaceInThePair() {
        open("The Road North, 30\u00a0%")
        compose.onNodeWithContentDescription("The Road North, 30\u00a0%").performMouseInput { moveTo(Offset(20f, 60f)) }
        compose.waitForIdle()
        val told = core.last("reader.pointer")!!
        assertEquals(told, listOf("0", "1"), Regex(""""page":(\d+)""").findAll(told).map { it.groupValues[1] }.toList())
        assertEquals(0, model().mouse.corner)
    }

    @Test
    @Config(qualifiers = "w1100dp-h800dp-land-mdpi")
    fun aTabletShowsTwoPagesAndThePanelBesideThem() {
        open("The Road North, 30\u00a0%")
        assertEquals(2, compose.onAllNodes(pageText).fetchSemanticsNodes().size)
        assertEquals("Here the words end above the lower bar too.", """{"width":1100.0,"roomBelow":69.0}""", rooms().single())
        compose.press("Contents and bookmarks")
        compose.press("The Bridge")
        awaitPages("The Bridge, 50\u00a0%")
        assertTrue(hasPanel())
        assertEquals("There is room for one page beside it.", 1, compose.onAllNodes(pageText).fetchSemanticsNodes().size)
    }

    /** What the core was told of the room that the words leave below them. */
    private fun rooms() = core.calls.filter { it.startsWith("books.resize ") }.map { it.substringAfter("books.resize ") }

    @Test
    fun onAPhoneTheWordsEndAboveTheLowerBarWhateverThatSays() {
        open()
        // Two rows of 48 dp, the line above them and 8 dp of air.
        assertEquals(listOf("""{"width":412.0,"roomBelow":105.0}"""), rooms())
        compose.press("Contents and bookmarks")
        compose.press("What the Ferryman Said about the Lamp on the Outer Mole")
        compose.press("Contents and bookmarks")
        compose.press("The Bridge")
        awaitPages("The Bridge, 50\u00a0%")
        val back = compose.onNodeWithContentDescription("Back to What the Ferryman Said about the Lamp on the Outer Mole, 37\u00a0%")
        val share = compose.onNodeWithText(" 37\u00a0%", useUnmergedTree = true).getUnclippedBoundsInRoot()
        assertTrue("The share is whole.", share.right <= back.getUnclippedBoundsInRoot().right && share.right - share.left > 30.dp)
        compose.onNodeWithText("The Bridge").assertDoesNotExist()
        compose.onNodeWithText("50\u00a0%").assertIsDisplayed()
        assertEquals("No page is laid out anew.", 1, rooms().size)
        back.performClick()
        awaitPages("What the Ferryman Said about the Lamp on the Outer Mole, 37\u00a0%")
    }

    @Test
    fun theKeyboardDoesNotLayThePagesOutAnew() {
        open()
        compose.openSearch("Contents and bookmarks")
        val before = compose.onNodeWithContentDescription("Place in the book").getUnclippedBoundsInRoot()
        for (height in listOf(300, 0)) {
            compose.runOnUiThread { compose.activity.raiseKeyboard(height) }
            compose.waitForIdle()
            assertEquals("The bar makes way for it.", height > 0, compose.onNodeWithContentDescription("Place in the book").getUnclippedBoundsInRoot() != before)
        }
        assertEquals(1, rooms().size)
    }

    @Test
    @Config(qualifiers = "w932dp-h430dp-land-mdpi")
    fun onAPhoneHeldSidewaysTheLowerBarHasOneRowAlsoBesideThePanel() {
        open("The Road North, 30\u00a0%")
        fun bars() = listOf("Back", "Place in the book").map { compose.barWith(it).getUnclippedBoundsInRoot().height.value }.sum()
        assertEquals(88f, bars(), 0.01f)
        compose.press("Contents and bookmarks")
        assertEquals(88f, bars(), 0.01f)
        assertEquals("""{"width":612.0,"roomBelow":52.0}""", rooms().last())
    }

    @Test
    fun theSliderNamesThePlaceUnderTheFingerAndOpensItWhenItIsLetGo() {
        open()
        val slider = compose.onNodeWithContentDescription("Place in the book")
        slider.performTouchInput {
            down(center)
            moveTo(center.copy(x = width * 0.75f))
        }
        val name = SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "A Letter from the Office, 75\u00a0%")
        compose.waitUntil("its name", 10_000) { compose.onAllNodes(name).fetchSemanticsNodes().isNotEmpty() }
        assertEquals(null, core.last("books.goTo"))
        slider.performTouchInput { up() }
        awaitPages("A Letter from the Office, 75\u00a0%")
        assertTrue(core.last("books.goTo")!!.startsWith("""{"share":0.7"""))

        slider.performSemanticsAction(SemanticsActions.RequestFocus)
        compose.pressKey(KeyEvent.KEYCODE_DPAD_LEFT)
        assertEquals("An arrow key passes what is in sight.", """{"by":-0.01}""", core.last("books.goTo"))
        slider.performSemanticsAction(SemanticsActions.SetProgress) { assertTrue(it(0f)) }
        awaitPages("0\u00a0%")
    }

    @Test
    fun aBookmarkOffersANoteThatStaysTypedUntilTheServerHasIt() {
        open()
        compose.press("Bookmark this page")
        awaitPages("$HERE, bookmarked")
        compose.onNodeWithText("The page is bookmarked").assertDoesNotExist()
        compose.press("Add a note")
        compose.onNode(isDialog()).assertExists()
        val field = compose.onNodeWithContentDescription("Note")
        field.performTextInput("Tell Ove")
        books.refusal = "The note could not be saved. Try again."
        compose.press("Save")
        compose.await("The note could not be saved. Try again.")
        field.assertTextContains("Tell Ove")
        books.refusal = null
        compose.press("Save")
        compose.awaitGone("Save")
        assertEquals("""{"bookId":"keeper","key":"bookmark-12","markId":"id-bookmark-12","note":"Tell Ove"}""", core.last("books.changeMark"))
    }

    @Test
    fun aRibbonWithWritingOpensItsNoteAndRemovesNothing() {
        books.marks += SampleBooks.Mark("keeper", "bookmark-12", 12, "Read this to Ove")
        open("$HERE, bookmarked")
        compose.press("Edit the note of this page")
        compose.onNodeWithContentDescription("Note").assertTextContains("Read this to Ove")
        assertEquals(null, core.last("books.switchBookmark"))
        // The button in the bar below the sheet has that for its name.
        compose.onNodeWithText("Remove the bookmark").performClick()
        compose.awaitGone("Save")
        assertEquals("""{"bookId":"keeper","key":"bookmark-12","markId":"id-bookmark-12"}""", core.last("books.removeMark"))
        awaitPages(HERE)
    }

    @Test
    fun theBookmarkInSightGoesAndComesBack() {
        books.pages["keeper"] = 9
        open("The Road North, 22\u00a0%, bookmarked")
        compose.press("Remove the bookmark")
        awaitPages("The Road North, 22\u00a0%")
        compose.press("Undo")
        awaitPages("The Road North, 22\u00a0%, bookmarked")
        assertEquals("""{"bookId":"keeper","marks":["bookmark-9"]}""", core.last("books.restoreMarks"))
    }

    @Test
    fun selectedWordsAreCopiedHighlightedAndGetANote() {
        open()
        books.select("Nobody on the quay")
        compose.press("Copy")
        val copied = compose.activity.getSystemService(ClipboardManager::class.java).primaryClip?.getItemAt(0)?.text
        assertEquals("Nobody on the quay", "$copied")

        books.select("Nobody on the quay")
        compose.press("Blue highlight")
        assertEquals("""{"color":"blue"}""", core.last("books.highlight"))
        compose.waitUntil(10_000) { !isThere("Copy") }

        books.select("Nobody on the quay")
        compose.press("Note")
        compose.onNode(hasText(HERE) and SemanticsMatcher.keyIsDefined(SemanticsProperties.Heading)).assertExists()
        compose.onNodeWithText("Nobody on the quay").assertExists()
        compose.onNode(hasSetTextAction()).performTextInput("Who was there?")
        compose.press("Save")
        assertEquals("""{"color":"yellow","note":"Who was there?"}""", core.last("books.highlight"))
    }

    @Test
    fun aHighlightChangesItsColorAndGoes() {
        open()
        books.pressMark("highlight-1")
        compose.press("Pink highlight")
        assertEquals("""{"bookId":"keeper","key":"highlight-1","markId":"id-highlight-1","color":"pink"}""", core.last("books.changeMark"))
        compose.press("Remove the highlight")
        assertEquals("""{"bookId":"keeper","key":"highlight-1","markId":"id-highlight-1"}""", core.last("books.removeMark"))
        compose.press("Undo")
        compose.waitUntil(10_000) { books.marks.any { it.key == "highlight-1" } }
    }

    @Test
    fun backClosesWhatIsOpenAndThenTheBook() {
        open()
        compose.press("Contents and bookmarks")
        back()
        assertFalse(hasPanel())
        books.select("Nobody on the quay")
        compose.waitUntil(10_000) { isThere("Copy") }
        back()
        assertEquals("""{"key":"escape"}""", core.last("books.press"))
        compose.waitUntil(10_000) { !isThere("Copy") }
        back()
        compose.await("Continue reading")
        compose.waitUntil(10_000) { core.following.none { it.startsWith("books.reader ") } }
    }

    /** Presses the number of a note. A screen reader reads its [words] by itself, as they come to a place that it knows by then. */
    private fun openNote(words: String) {
        val read = mutableMapOf<Int, MutableSet<String>>()
        val places = SemanticsMatcher.keyIsDefined(SemanticsProperties.LiveRegion) and SemanticsMatcher.keyIsDefined(SemanticsProperties.Text)
        books.pressNote()
        compose.waitUntil(words, 10_000) {
            for (place in compose.onAllNodes(places).fetchSemanticsNodes()) read.getOrPut(place.id, ::linkedSetOf) += place.config[SemanticsProperties.Text].joinToString("")
            read.values.any { words in it.last() }
        }
        assertEquals("", read.values.single { words in it.last() }.first())
    }

    @Test
    fun aNoteOpensInASheetOnAPhone() {
        open()
        openNote("The account was first printed in The Harbour Almanac for 1911, and not in the year that the title page names.")
        compose.onNode(isDialog()).assertExists()
        compose.press("Go to the note")
        awaitPages("Notes, 97\u00a0%")
        assertTrue("goToNote", core.calls.any { it.startsWith("books.goToNote ") })
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun aNoteOpensBesideItsNumberOnATabletAndBackClosesIt() {
        open("The Road North, 30\u00a0%")
        openNote("See also the letter of the 4th of March.")
        compose.onNode(isDialog()).assertDoesNotExist()
        back()
        compose.awaitGone("Go to the note")
        assertTrue(core.calls.any { it.startsWith("books.closeNote ") })
        awaitPages("The Road North, 30\u00a0%")
    }

    private fun started() = shadowOf(RuntimeEnvironment.getApplication()).nextStartedActivity ?: shadowOf(compose.activity).nextStartedActivity

    @Test
    fun aLinkOutOfTheBookAsksBeforeTheBrowserOpens() {
        open()
        books.pressLink("https://quay.baander.app/timetable")
        compose.await("https://quay.baander.app/timetable")
        compose.press("Cancel")
        compose.awaitGone("Open quay.baander.app in the browser?")
        assertEquals(null, started())

        books.pressLink("https://quay.baander.app/timetable")
        compose.press("Open")
        val asked = started()
        assertEquals(Intent.ACTION_VIEW to "https://quay.baander.app/timetable", asked.action to asked.dataString)
        compose.awaitGone("Open quay.baander.app in the browser?")
    }

    @Test
    fun aPartThatFailedCanBeTriedAgain() {
        open()
        books.fail("This part of the book could not be loaded.")
        compose.await("This part of the book could not be loaded.")
        compose.press("Try again")
        compose.awaitGone("This part of the book could not be loaded.")
        assertTrue(core.calls.any { it.startsWith("books.retrySections ") })
    }

    @Test
    fun aBookThatIsBeingPreparedShowsWhatIsKnownOfIt() {
        books.status = "preparing"
        open(shown = "")
        compose.await("Opening the book…")
        assertFalse("There is nothing to use it for yet.", isThere("View"))
        books.prepare()
        awaitPages(HERE)
        compose.awaitGone("Opening the book…")
        assertEquals("The engine was there from the start.", 1, core.calls.count { it.startsWith("books.hear ") })
    }

    @Test
    fun aBookThatCannotBeOpenedSaysWhy() {
        books.status = "failed"
        books.message = "The book could not be prepared for reading."
        open(shown = "")
        compose.await("The book could not be prepared for reading.")
        compose.press("Try again")
        assertTrue("books.reader retry" in core.calls)
    }

    @Test
    fun anotherEngineGoesOnWhereAnEndedOneWasUntilTheyEndOneAfterTheOther() {
        open()
        fun ready() = core.calls.count { it == """books.hear {"event":{"type":"ready"}}""" }
        fun end() = compose.runOnUiThread { model().lose(books.engine) }.also { compose.waitForIdle() }
        end()
        assertEquals(2, ready())
        awaitPages(HERE)
        end()
        hear("""{"type":"place","by":"turn"}""")
        end()
        end()
        assertEquals("After a turn they count anew.", 5, ready())
        end()
        compose.await("The pages of this book closed unexpectedly.")
        compose.press("Try again")
        awaitPages(HERE)
        assertEquals(6, ready())
    }

    @Test
    fun enginesThatEndWhileNobodySeesThePagesSayNothingOfTheBook() {
        open()
        compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)
        // The model hears that from a coroutine.
        compose.waitForIdle()
        repeat(4) { compose.runOnUiThread { model().lose(books.engine) } }
        compose.activityRule.scenario.moveToState(Lifecycle.State.RESUMED)
        awaitPages(HERE)
        assertFalse(compose.onAllNodes(hasText("Try again")).fetchSemanticsNodes().isNotEmpty())
    }

    @Test
    fun whatIsNoMessageOfTheEngineIsLeftAlone() {
        open()
        for (event in listOf("", "[]", "7", "{", "\"ready\"")) hear(event)
        assertEquals(1, core.calls.count { it.startsWith("books.hear ") })
        compose.runOnUiThread { model().hear("""{"type":"tap"}""") { } }
        assertEquals("It is of an engine that is gone.", 1, core.calls.count { it.startsWith("books.hear ") })
    }

    @Test
    fun theEngineOfAClosedBookSpeaksForNoOtherOne() {
        open()
        val closed = model()
        back()
        compose.await("Continue reading")
        compose.runOnUiThread { closed.hear("""{"type":"tap"}""", books.engine) }
        assertEquals(1, core.calls.count { it.startsWith("books.hear ") })
    }

    @Test
    fun aTapThatTheEngineReportsTakesTheControlsAwayAndBringsThemBack() {
        open(withControls = false)
        compose.mainClock.advanceTimeBy(4_000)
        compose.waitUntil("nobody uses them", 10_000) { !isThere("View") }
        hear("""{"type":"tap","zone":"middle","hand":"finger"}""")
        compose.waitUntil("they are there", 10_000) { isThere("View") }
        hear("""{"type":"tap","zone":"middle","hand":"finger"}""")
        compose.waitUntil("they are away", 10_000) { !isThere("View") }
    }

    @Test
    fun aWindowThatChangesKeepsTheEngineAndThePlace() {
        compose.activity.turnOnScreenReader()
        var window by mutableStateOf(DpSize(412.dp, 800.dp))
        compose.setContent { Box(Modifier.size(window)) { books.Content(app) } }
        compose.press("Reading")
        compose.press("The Lighthouse Keeper")
        awaitPages(HERE)
        compose.readOn()
        window = DpSize(412.dp, 500.dp)
        awaitPages("The Road North, 32\u00a0%")
        assertEquals(1, core.calls.count { it.startsWith("books.hear ") })
    }

    @Test
    fun theViewHasTheChoicesOfABook() {
        open()
        compose.press("View")
        compose.press("Scroll")
        assertEquals("""{"pages":"scroll"}""", core.last("books.setView"))
        compose.onNodeWithText("Back to 100 %").assertIsNotEnabled()
        compose.press("Larger")
        assertEquals("""{"size":110}""", core.last("books.setView"))
        compose.await("Text size, 110 %")
        compose.onNodeWithText("Back to 100 %").assertIsEnabled()
        compose.onNodeWithText("Warm").performScrollTo().performClick()
        assertEquals("""{"paper":"warm"}""", core.last("books.setView"))
    }

    @Test
    fun aBookWithAFixedLayoutHasNoChoicesForItsText() {
        books.isFixed = true
        open()
        compose.press("View")
        compose.await("Two where they fit")
        for (gone in listOf("Text size, 100 %", "Larger", "Margins", "Lines", "Typeface")) compose.onNodeWithText(gone).assertDoesNotExist()
        compose.onNodeWithText("Paper").assertExists()
    }

    @Test
    fun theSearchInTheBookLeadsToItsFinds() {
        open()
        compose.openSearch("Contents and bookmarks")
        compose.onNodeWithContentDescription("Words on the pages").assertIsFocused()
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("the lamp")
        compose.press("Search the pages")
        compose.await("4 finds")
        assertEquals("""{"q":"the lamp"}""", core.last("books.enterSearch"))
        // What looks like markup in the text of a book is text.
        compose.onNodeWithText("The Bridge, 67\u00a0%").assertTextContains("…and said that the lamp had burned <i>all</i> night, whatever the harbour office wrote…")
        compose.press("The Bridge, 67\u00a0%")
        awaitPages("The Bridge, 67\u00a0%")
        assertEquals("""{"index":3}""", core.last("books.goToFind"))
        // The strip has the place of the chapter, and the share stays.
        compose.onNodeWithText("4 of 4").assertIsDisplayed()
        compose.onNodeWithText("67\u00a0%").assertIsDisplayed()
        compose.onNodeWithText("The Bridge").assertDoesNotExist()
        compose.press("Previous find")
        awaitPages("The Bridge, 55\u00a0%")
        compose.press("End the search")
        compose.awaitGone("3 of 4")
        compose.press("Back to $HERE")
        awaitPages(HERE)
    }

    @Test
    fun theEndOfABookOpensTheNextOneInItsPlace() {
        books.pages["keeper"] = 38
        open("The Bridge, 95\u00a0%".replace("The Bridge", "A Letter from the Office"))
        compose.readOn()
        awaitPages("Notes, 97\u00a0%")
        compose.onNodeWithText("Winter Ferries").assertIsDisplayed()
        compose.press("Next book")
        compose.waitUntil("the next book", 10_000) { """"bookId":"ferries"""" in opened() }
        awaitPages("0\u00a0%")
        back()
        compose.await("Continue reading")
    }

    @Test
    fun theEndOfABookWithoutANextOneLeadsToAllBooks() {
        books.pages["letters"] = 39
        open("Notes, 97\u00a0%", title = "Letters from the Harbour Office, with a Map of the Quays")
        compose.press("All books")
        compose.onNode(hasText("Books") and isSelectable()).assertIsSelected()
        compose.await("Authors")
    }

    @Test
    fun anEnlargedPictureHasTheWindowUntilSomebodyGoesBack() {
        open(withControls = false)
        books.enlarge("picture")
        compose.await("Whole page")
        assertFalse("The bars stay away.", isThere("Contents and bookmarks"))
        back()
        assertEquals("{}", core.last("books.shrink"))
        compose.awaitGone("Whole page")
        books.enlarge("table")
        compose.press("Whole page")
        compose.awaitGone("Whole page")
        awaitPages(HERE)
    }

    @Test
    @Config(qualifiers = "w1100dp-h800dp-land-mdpi")
    fun eachOfTwoPagesOfABookHasItsOwnRibbon() {
        open("The Road North, 30\u00a0%")
        compose.press("Bookmark the right page")
        assertEquals("""{"page":1}""", core.last("books.switchBookmark"))
        awaitPages("The Road North, 30\u00a0%, bookmarked")
        val offer = compose.onNodeWithText("Add a note").getUnclippedBoundsInRoot()
        assertTrue("at the right page: $offer", offer.left > 550.dp)
    }

    @Test
    fun theTypefaceIsThatOfThePublisherOrOneOfTheApp() {
        open()
        compose.press("View")
        compose.onNodeWithText("Easy to read").performScrollTo().performClick()
        assertEquals("""{"typeface":"readable"}""", core.last("books.setView"))
        compose.onNodeWithText("Easy to read").assertIsSelected()
    }

    @Test
    fun aScreenReaderReadsThePagesInTheirLanguageAndHearsTheTurn() {
        open()
        val node = compose.onNode(pageText).fetchSemanticsNode()
        val text = node.config[SemanticsProperties.Text].single()
        assertTrue(text.text.startsWith("“You can hear her,”"))
        assertEquals("en", text.spanStyles.single().item.localeList?.first()?.toLanguageTag())
        val order = compose.readingOrder()
        assertTrue("$order", order.indexOfFirst { "You can hear her" in it } > order.indexOf("Next page"))
    }

    @Test
    fun fromRightToLeftTheButtonAtTheLeftLeadsToTheNextPage() {
        books.isMirrored = true
        open()
        val next = compose.onNodeWithContentDescription("Next page").fetchSemanticsNode().boundsInRoot
        assertTrue(next.left < compose.onNodeWithContentDescription("Previous page").fetchSemanticsNode().boundsInRoot.left)
        compose.onNodeWithContentDescription("Place in the book").performTouchInput { click(centerLeft) }
        awaitPages("Notes, 100\u00a0%")
    }

    @Test
    fun aBrowserViewThatIsTooOldSaysWhatToDo() {
        books.browser = BrowserProblem("com.google.android.webview", "Android System WebView", "120")
        open(shown = "")
        compose.await("This device shows books with Android System WebView, whose version 120 is too old. Books need version 133 or later.")
        assertTrue("The book is not opened.", core.followed.none { it == "books.reader" })
        compose.press("Open the app store")
        assertEquals("market://details?id=com.google.android.webview", started().dataString)
        back()
        compose.await("Continue reading")
    }

    private companion object {
        const val HERE = "The Road North, 30\u00a0%"

        /** The text of a page, which only a screen reader gets. */
        val pageText = SemanticsMatcher("has the text of a page") { node ->
            node.config.getOrElse(SemanticsProperties.Text) { emptyList() }.any { '\n' in it.text }
        }
    }
}
