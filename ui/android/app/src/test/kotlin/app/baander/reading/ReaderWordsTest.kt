package app.baander.reading

import android.content.ClipboardManager
import androidx.activity.ComponentActivity
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.hapticfeedback.HapticFeedback
import androidx.compose.ui.hapticfeedback.HapticFeedbackType
import androidx.compose.ui.platform.LocalHapticFeedback
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.semantics.getOrNull
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.TouchInjectionScope
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsNotFocused
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.click
import androidx.compose.ui.test.hasContentDescription
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.junit4.v2.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithText
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performMouseInput
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.unit.Density
import app.baander.Page
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.press
import app.baander.turnOnScreenReader
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** What a person does with the words of a page: they select, copy and highlight them. The client core decides what a touch means. */
@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReaderWordsTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core
    private val reading = SampleReading(core).also { it.into(app) }

    private val ticks = mutableListOf<HapticFeedbackType>()
    private val haptics = object : HapticFeedback {
        override fun performHapticFeedback(hapticFeedbackType: HapticFeedbackType) {
            ticks += hapticFeedbackType
        }
    }

    private fun open() {
        compose.activity.turnOnScreenReader()
        compose.setContent { CompositionLocalProvider(LocalHapticFeedback provides haptics) { app.Content() } }
        compose.await("Recently played")
        compose.press("Reading")
        compose.press("Harbour Weekly")
        awaitPages("Page 12 of 64")
    }

    private fun isThere(label: String) = compose.onAllNodes(hasContentDescription(label)).fetchSemanticsNodes().isNotEmpty()
    private fun awaitPages(shown: String) = compose.waitUntil(shown, 10_000) { isThere(shown) }
    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun pages() = compose.onNodeWithContentDescription("Page 12 of 64")
    private fun phasesOf(name: String) = core.calls.filter { it.startsWith("reading.$name ") }.map { it.substringAfter("\"phase\":\"").substringBefore('"') }

    private fun select(words: IntRange, isMoving: Boolean = false, byFinger: Boolean = true) {
        reading.select(12, words, isMoving, byFinger)
        compose.waitForIdle()
    }

    /** Where the pages of the open issue are now, and what is on them. */
    private val density get() = Density(compose.density.density)
    private val reader get() = app.grethe.reader(Page.Reader("harbour-53"), left = null).reader
    private fun placeOf(box: Reader.Box): Rect = box.on(density.placeOf(12, reader, Offset.Zero)!!)
    private val handles get() = density.handlesIn(reader, Offset.Zero, Rect(0f, 80f, 618f, 1200f))

    @Test
    fun theFirstSelectedWordTicksAndTheBarWaitsForTheFinger() {
        open()
        select(1..1, isMoving = true)
        select(1..3, isMoving = true)
        assertEquals(listOf(HapticFeedbackType.LongPress), ticks)
        assertFalse(isThere("Copy"))
        select(1..3)
        val copy = compose.onNodeWithContentDescription("Copy").assertIsDisplayed().assertIsNotFocused()
        assertFalse("Nothing is there to be removed.", isThere("Remove the highlight"))
        assertTrue("It covers no word.", copy.fetchSemanticsNode().boundsInRoot.bottom < placeOf(reader.selection!!.box).top)
    }

    @Test
    fun wordsThatNoFingerHasSelectedHaveNoHandlesAndDoNotTick() {
        open()
        select(1..1, byFinger = false)
        compose.onNodeWithContentDescription("Copy").assertIsDisplayed()
        assertEquals(emptyList<HapticFeedbackType>(), ticks)
        assertEquals(emptyList<Handle>(), handles)
    }

    @Test
    fun aHandleTakesItsFingerForItselfAndTheOtherEndStays() {
        open()
        select(1..1)
        val (start, end) = handles
        pages().performTouchInput { down(end.knob) }
        compose.waitForIdle()
        assertFalse("The bar goes away for the finger.", isThere("Copy"))
        pages().performTouchInput {
            moveBy(Offset(300f, 0f))
            up()
        }
        compose.waitForIdle()
        assertEquals(listOf("down", "move", "up"), phasesOf("select"))
        assertTrue(core.last("reading.select")!!.startsWith("""{"handle":"end","phase":"up","x":"""))
        assertEquals("No finger is on the page.", emptyList<String>(), phasesOf("touch"))
        assertEquals(start.x, handles[0].x)
        assertTrue(handles[1].x > end.x)
        compose.onNodeWithContentDescription("Copy").assertIsDisplayed()

        pages().performTouchInput {
            down(handles[0].knob)
            cancel()
        }
        assertEquals("cancel", phasesOf("select").last())
        pages().performTouchInput { click(center) }
        assertEquals(listOf("down", "up"), phasesOf("touch"))
    }

    @Test
    fun copiedWordsAreInTheClipboardAndNoLongerSelected() {
        open()
        select(0..2)
        compose.press("Copy")
        compose.waitUntil(10_000) { !isThere("Copy") }
        val clip = compose.activity.getSystemService(ClipboardManager::class.java).primaryClip!!
        assertEquals("library opens its", clip.getItemAt(0).text.toString())
        assertEquals("""{"key":"escape"}""", core.last("reading.press"))
    }

    private fun spokenText() = compose.onAllNodes(SemanticsMatcher.expectValue(SemanticsProperties.LiveRegion, LiveRegionMode.Polite)).fetchSemanticsNodes()
        .mapNotNull { node -> node.config.getOrNull(SemanticsProperties.Text)?.joinToString()?.trim('\u200B') }.firstOrNull { it.isNotEmpty() }

    @Test
    fun aColorHighlightsTheWordsAndAScreenReaderOpensTheirBarAgain() {
        open()
        select(0..2)
        compose.press("Green highlight")
        assertEquals("""{"color":"green"}""", core.last("reading.highlight"))
        compose.waitUntil(10_000) { !isThere("Copy") }
        assertEquals("Highlighted in green", spokenText())

        compose.onNodeWithContentDescription("Green highlight, page 12, library opens its").performSemanticsAction(SemanticsActions.OnClick)
        assertEquals("""{"key":"highlight-12-0"}""", core.last("reading.openHighlight"))
        compose.waitUntil(10_000) { isThere("Remove the highlight") }
        compose.onNodeWithContentDescription("Copy").assertIsFocused()
        compose.onNodeWithContentDescription("Green highlight").assertIsSelected()
        compose.press("Pink highlight")
        assertEquals("""{"issueId":"harbour-53","markId":"highlight-12-0","color":"pink"}""", core.last("reading.changeMark"))
        compose.onNodeWithContentDescription("Pink highlight").assertIsSelected()

        compose.press("Remove the highlight")
        compose.await("The highlight on page 12 was removed")
        assertFalse(isThere("Remove the highlight"))
        compose.press("Undo")
        compose.waitUntil(10_000) { isThere("Pink highlight, page 12, library opens its") }
    }

    @Test
    fun aNoteForSelectedWordsIsSentAgainAfterARefusal() {
        open()
        select(0..2)
        compose.press("Note")
        val field = compose.onNode(hasContentDescription("Note") and SemanticsMatcher.keyIsDefined(SemanticsActions.SetText))
        field.performTextInput("For Preben")
        reading.refusal = "The highlight could not be saved. Try again."
        compose.press("Save")
        compose.await("The highlight could not be saved. Try again.")
        field.assertTextContains("For Preben")
        reading.refusal = null
        compose.press("Save")
        compose.awaitGone("Save")
        assertEquals("""{"color":"yellow","note":"For Preben"}""", core.last("reading.highlight"))
        compose.await("The note was saved")

        compose.onNodeWithContentDescription("Yellow highlight, page 12, library opens its").performSemanticsAction(SemanticsActions.OnClick)
        compose.press("Edit the note")
        field.assertTextContains("For Preben")
    }

    @Test
    fun backEndsTheSelectionBeforeItLeavesTheIssueAndATurnEndsItToo() {
        open()
        select(0..2)
        back()
        assertEquals("""{"key":"escape"}""", core.last("reading.press"))
        assertFalse(isThere("Copy"))
        pages().assertIsDisplayed()

        select(0..2)
        assertFalse("The buttons at the sides would lie over the handles.", isThere("Next page"))
        compose.onNodeWithContentDescription("Page").performSemanticsAction(SemanticsActions.SetProgress) { it(12f / 63) }
        awaitPages("Page 13 of 64")
        assertFalse(isThere("Copy"))
        back()
        compose.await("Continue reading")
    }

    @Test
    fun wordsThatCannotBeHighlightedCanStillBeCopied() {
        reading.problem = "A highlight has at most 4,000 characters. Select less."
        open()
        select(0..2)
        compose.await("A highlight has at most 4,000 characters. Select less.")
        for (button in listOf("Yellow highlight", "Pink highlight", "Note")) compose.onNodeWithContentDescription(button).assertIsNotEnabled()
        compose.press("Copy")
        assertEquals("{}", core.last("reading.selectedText"))
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun whereThePagesHaveTheRoomTheBarSaysWhatItDoesInWords() {
        reading.highlight(12, "blue", 0..2)
        compose.setContent { app.Content() }
        compose.press("Reading")
        compose.press("Harbour Weekly")
        awaitPages("Pages 12 and 13 of 64")
        compose.onNodeWithContentDescription("Blue highlight, page 12, library opens its").performSemanticsAction(SemanticsActions.OnClick)
        compose.waitUntil("the bar", 10_000) { isThere("Yellow highlight") }
        for (word in listOf("Copy", "Note", "Remove")) compose.onNodeWithText(word).assertIsDisplayed()
        assertEquals("It is in the upper bar, too.", 2, compose.onAllNodesWithText("Search").fetchSemanticsNodes().size)
        // A screen reader still hears the whole of it.
        for (name in listOf("Add a note", "Remove the highlight")) compose.onNodeWithContentDescription(name).assertIsDisplayed()
    }

    @Test
    fun aMouseSaysThatItIsOneAndBringsTheControlsBackWhereTheCoreSaysSo() {
        compose.setContent { app.Content() }
        compose.press("Reading")
        compose.press("Harbour Weekly")
        awaitPages("Page 12 of 64")
        compose.mainClock.advanceTimeBy(4_000)
        compose.waitForIdle()
        assertFalse(isThere("Next page"))
        pages().performMouseInput { moveTo(center) }
        compose.waitForIdle()
        assertTrue(core.last("reader.pointer")!!.startsWith("""{"x":206.0,"y":446.0,"width":412.0,"height":892.0,"time":"""))
        assertFalse("It only rests there.", isThere("Next page"))
        pages().performMouseInput { moveTo(topCenter + Offset(0f, 30f)) }
        compose.waitForIdle()
        assertTrue(isThere("Next page"))
        pages().performMouseInput { click(center) }
        assertTrue(core.last("reading.touch")!!.endsWith(""""mouse":true}"""))
    }

    @Test
    fun aPageThatASearchHasFoundOpensWithItsWords() {
        compose.activity.turnOnScreenReader()
        compose.setContent { app.Content() }
        compose.await("Recently played")
        compose.press("Reading")
        compose.onNodeWithContentDescription("Words on the pages").performTextInput("harbour library")
        compose.press("Search the pages")
        compose.press("Page 12")
        awaitPages("Page 12 of 64")
        assertTrue(""""page":12,"q":"harbour library"""" in core.following.last { it.startsWith("reading.reader ") })
        assertEquals("The core knows the words already.", null, core.last("reading.find"))
    }

    @Test
    fun aHighlightStandsAmongTheBookmarksWithItsNote() {
        reading.highlight(30, "blue", 0..2, note = "Ask Ove")
        open()
        compose.press("Pages and bookmarks")
        compose.press("Bookmarks")
        compose.onNode(hasText(SampleReading.textOf(30, 0..2))).assertTextContains("Ask Ove")
        compose.press("Blue highlight, page 30, ${SampleReading.textOf(30, 0..2)}")
        awaitPages("Page 30 of 64")
    }
}
