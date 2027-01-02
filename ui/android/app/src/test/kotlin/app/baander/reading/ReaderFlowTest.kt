package app.baander.reading

import android.graphics.Color
import android.os.Looper
import android.view.KeyEvent
import androidx.activity.ComponentActivity
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.input.key.Key
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.semantics.LiveRegionMode
import androidx.compose.ui.semantics.SemanticsActions
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.ExperimentalTestApi
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.TouchInjectionScope
import androidx.compose.ui.test.assert
import androidx.compose.ui.test.assertHeightIsAtLeast
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.assertIsEnabled
import androidx.compose.ui.test.assertIsFocused
import androidx.compose.ui.test.assertIsNotEnabled
import androidx.compose.ui.test.assertIsNotSelected
import androidx.compose.ui.test.assertIsOff
import androidx.compose.ui.test.assertIsOn
import androidx.compose.ui.test.assertIsSelected
import androidx.compose.ui.test.assertTextContains
import androidx.compose.ui.test.assertWidthIsAtLeast
import androidx.compose.ui.test.click
import androidx.compose.ui.test.getUnclippedBoundsInRoot
import androidx.compose.ui.test.hasClickAction
import androidx.compose.ui.test.hasSetTextAction
import androidx.compose.ui.test.hasText
import androidx.compose.ui.test.isSelectable
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onAllNodesWithContentDescription
import androidx.compose.ui.test.onNodeWithContentDescription
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.onRoot
import androidx.compose.ui.test.performClick
import androidx.compose.ui.test.performImeAction
import androidx.compose.ui.test.performKeyInput
import androidx.compose.ui.test.performMouseInput
import androidx.compose.ui.test.performScrollTo
import androidx.compose.ui.test.performSemanticsAction
import androidx.compose.ui.test.performTextClearance
import androidx.compose.ui.test.performTextInput
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.performTrackpadInput
import androidx.compose.ui.test.pressKey
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.height
import androidx.compose.ui.unit.width
import androidx.lifecycle.Lifecycle
import app.baander.TestApp
import app.baander.await
import app.baander.awaitGone
import app.baander.barWith
import app.baander.openSearch
import app.baander.pictureOfTop
import app.baander.playing.SamplePlaying.showSong
import app.baander.press
import app.baander.pressKey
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
import org.robolectric.Shadows.shadowOf
import org.robolectric.annotation.Config

/** What a person does with the pages of an open issue, and what of it the client core hears. */
@OptIn(ExperimentalTestApi::class)
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReaderFlowTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val app = TestApp()
    private val core = app.core
    private val reading = SampleReading(core).also { it.into(app) }

    /** Opens the issue that was left at page 12. */
    private fun open(textSize: Float = 1f, shown: String = "Page 12 of 64", title: String = "Harbour Weekly") {
        compose.setContent {
            CompositionLocalProvider(LocalDensity provides Density(LocalDensity.current.density, textSize)) { app.Content() }
        }
        compose.await("Recently played")
        compose.press("Reading")
        compose.press(title)
        awaitPages(shown)
    }

    /** Opens a comic that is read from right to left. */
    private fun openTale(page: Int = 12, shown: String = "Page $page of 64") {
        reading.addTales(page)
        reading.bookmarks.clear()
        open(shown = shown, title = "Sample Tales")
    }

    private fun pages(shown: String) = compose.onNodeWithContentDescription(shown)
    private fun awaitPages(shown: String) = compose.waitUntil(shown, 10_000) { isThere(shown) }
    private fun isThere(label: String) = compose.onAllNodesWithContentDescription(label).fetchSemanticsNodes().isNotEmpty()
    private fun back() = compose.runOnUiThread { compose.activity.onBackPressedDispatcher.onBackPressed() }.also { compose.waitForIdle() }
    private fun isReading() = core.following.any { it.startsWith("reading.reader ") }
    private fun awaitCall(name: String, parameters: String) = compose.waitUntil("$name $parameters", 5_000) { core.last(name) == parameters }

    /** What the core was told of the fingers. */
    private fun phases() = core.calls.filter { it.startsWith("reading.touch ") }.map { it.substringAfter("\"phase\":\"").substringBefore('"') }

    private fun letControlsRest() {
        compose.mainClock.advanceTimeBy(4_000)
        compose.waitForIdle()
    }

    @Test
    fun theCoreHearsHowLargeTheWindowIs() {
        open()
        assertEquals("""{"width":412.0,"height":892.0,"pixelRatio":1.5}""", core.last("reading.resize"))
        compose.onNodeWithText(SampleReading.headlineOf(12), substring = true).assertIsDisplayed()
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun aTabletOnItsSideShowsTwoPagesAndMovesThePairs() {
        compose.activity.turnOnScreenReader()
        open(shown = "Pages 12 and 13 of 64")
        for (page in 12..13) compose.onNodeWithText("${SampleReading.headlineOf(page)}.", substring = true).assertIsDisplayed()
        compose.press("View")
        compose.press("Move pairs by one page")
        awaitPages("Pages 11 and 12 of 64")
        // The pages have the whole window.
        assertEquals(0, compose.onAllNodes(hasText("Account and settings")).fetchSemanticsNodes().size)
    }

    @Test
    @Config(qualifiers = "w800dp-h1280dp-port-mdpi")
    fun anUprightTabletShowsOnePage() {
        open()
        assertFalse(isThere("Pages 12 and 13 of 64"))
        compose.press("View")
        assertEquals(0, compose.onAllNodes(hasText("Move pairs by one page")).fetchSemanticsNodes().size)
    }

    @Test
    fun backLeavesTheZoomFirstAndThenTheReader() {
        open()
        reading.zoomTo(2.5)
        compose.waitForIdle()
        back()
        assertEquals("""{"key":"escape"}""", core.last("reading.press"))
        pages("Page 12 of 64").assertIsDisplayed()
        back()
        compose.await("Continue reading")
        compose.waitUntil(10_000) { !isReading() }
    }

    @Test
    fun everyTapIsForTheCoreAloneAlsoAtTheEdges() {
        open()
        letControlsRest()
        for (edge in listOf(20.dp, 206.dp, 392.dp)) pages("Page 12 of 64").performTouchInput { click(center.copy(x = edge.toPx())) }
        assertEquals(List(3) { listOf("down", "up") }.flatten(), phases())
        for (name in listOf("press", "turn", "goTo")) assertEquals("One of them would turn twice.", null, core.last("reading.$name"))
    }

    @Test
    fun theCoreHearsOfTheWheelOfAMouse() {
        open()
        letControlsRest()
        pages("Page 12 of 64").performMouseInput {
            moveTo(center)
            scroll(1f)
        }
        val turned = core.last("reading.wheel")!!
        assertTrue(turned, turned.startsWith("""{"x":206.0,"y":446.0,"right":0.0,"down":100.0,"zooms":false,"time":"""))
        compose.onRoot().performKeyInput { keyDown(Key.CtrlLeft) }
        pages("Page 12 of 64").performMouseInput { scroll(-1f) }
        compose.onRoot().performKeyInput { keyUp(Key.CtrlLeft) }
        assertTrue(core.last("reading.wheel")!!, """"down":-100.0,"zooms":true""" in core.last("reading.wheel")!!)
        assertEquals("It is no finger.", emptyList<String>(), phases())
    }

    @Test
    fun twoFingersOnATouchpadAreAWheelForTheCore() {
        open()
        letControlsRest()
        pages("Page 12 of 64").performTrackpadInput {
            moveTo(center)
            panStart()
            // They push the page up, 60 pixels or 40 dp.
            panMoveBy(Offset(0f, -60f))
            panEnd()
        }
        val moved = core.last("reading.wheel")!!
        assertTrue(moved, """"down":40.0,"zooms":false""" in moved)
        assertEquals(emptyList<String>(), phases())
    }

    private fun button(name: String) = compose.onNodeWithContentDescription(name)

    @Test
    fun fromRightToLeftTheButtonAtTheLeftLeadsToTheNextPage() {
        compose.activity.turnOnScreenReader()
        openTale(page = 1)
        assertTrue(button("Next page").getUnclippedBoundsInRoot().left < button("Previous page").getUnclippedBoundsInRoot().left)
        button("Previous page").assertIsNotEnabled()
        compose.press("Next page")
        awaitPages("Page 2 of 64")
        assertEquals("""{"step":1}""", core.last("reading.turn"))
        compose.press("Previous page")
        awaitPages("Page 1 of 64")
        assertEquals("""{"step":-1}""", core.last("reading.turn"))
    }

    @Test
    fun fromRightToLeftTheSliderBeginsAtTheRight() {
        compose.activity.turnOnScreenReader()
        openTale()
        val slider = button("Page")
        slider.performTouchInput {
            down(center)
            moveTo(centerLeft)
        }
        field.assertTextContains("64")
        slider.performTouchInput { up() }
        awaitPages("Page 64 of 64")
        slider.performTouchInput { click(centerRight) }
        awaitPages("Page 1 of 64")
        slider.performSemanticsAction(SemanticsActions.SetProgress) { assertTrue(it(1f)) }
        awaitPages("Page 64 of 64")
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun aScreenReaderReadsThePagesOfAPairInTheirOrder() {
        reading.rightToLeft += "harbour"
        compose.activity.turnOnScreenReader()
        open(shown = "Pages 12 and 13 of 64")
        fun words(page: Int) = compose.onNodeWithText("${SampleReading.headlineOf(page)}.", substring = true)
        assertTrue(words(12).getUnclippedBoundsInRoot().left > words(13).getUnclippedBoundsInRoot().left)
        val heard = compose.readingOrder()
        val places = (12..13).map { page -> heard.indexOfFirst { it.startsWith(SampleReading.headlineOf(page)) } }
        assertTrue("$places in $heard", places[0] in 0..<places[1])
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-xhdpi")
    fun aLongStripIsEnlargedOnAWideScreen() {
        reading.aspect = 0.05f
        reading.view += mapOf("fit" to "width", "layout" to "one")
        openTale()
        // The page would be 10,240 pixels wide and 204,800 high.
        reading.zoomTo(4.0)
        compose.waitForIdle()
        pages("Page 12 of 64").assertIsDisplayed()
    }

    @Test
    fun aComicOffersNoSearchAndSaysItsStoryInTheUpperBar() {
        compose.activity.turnOnScreenReader()
        openTale()
        compose.onNodeWithText("No. 2, 2019 · A Quiet Day").assertIsDisplayed()
        button("Pages and bookmarks").assertIsDisplayed()
        button("Search this issue").assertDoesNotExist()
    }

    private val upperBar get() = compose.barWith("Back").getUnclippedBoundsInRoot()
    private val lowerBar get() = compose.barWith("Page number").getUnclippedBoundsInRoot()

    @Test
    @Config(qualifiers = "w932dp-h430dp-land-mdpi")
    fun onAPhoneHeldSidewaysTheBarsLeaveThePagesTheirRoom() {
        reading.controlsRest = 3_600_000
        open(shown = "Pages 12 and 13 of 64")
        for (panel in listOf("closed", "open")) {
            assertEquals("With the panel $panel", 88f, (upperBar.height + lowerBar.height).value, 0.01f)
            // What a finger presses reaches over the page beside its bar.
            for (name in listOf("Back", "Pages and bookmarks", "Page", "Page number")) button(name).assertHeightIsAtLeast(48.dp)
            if (panel == "closed") compose.press("Pages and bookmarks")
        }
        assertEquals(612.dp, lowerBar.width)
    }

    @Test
    fun anUprightPhoneHasTheTitleInThePlaceOfTheSearch() {
        open()
        button("Search this issue").assertDoesNotExist()
        compose.openSearch()
        compose.onNodeWithContentDescription("Words on the pages").assertIsFocused()
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun aWideUpperBarHasWords() {
        open(shown = "Pages 12 and 13 of 64")
        for (word in listOf("Search", "Pages", "View")) compose.onNode(hasText(word) and hasClickAction()).assertIsDisplayed()
        compose.press("Search this issue")
        button("Search this issue").assertIsOn()
        button("Pages and bookmarks").assertIsOff()
    }

    @Test
    fun onAPhoneTheWayBackStandsAboveTheLowerBar() {
        open()
        compose.press("Pages and bookmarks")
        compose.press("Page 14")
        awaitPages("Page 14 of 64")
        val back = compose.onNodeWithText("Back to page 12").assertIsDisplayed().getUnclippedBoundsInRoot()
        assertTrue("$back over $lowerBar", back.bottom <= lowerBar.top)
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun whereThereIsRoomItStandsInTheLowerBarAndTheSliderKeepsItsLength() {
        open(shown = "Pages 12 and 13 of 64")
        val slider = button("Page").getUnclippedBoundsInRoot()
        compose.press("Pages and bookmarks")
        compose.press("Page 14")
        awaitPages("Pages 14 and 15 of 64")
        compose.press("Pages and bookmarks")
        val back = compose.onNodeWithText("Back to page 12").assertIsDisplayed().getUnclippedBoundsInRoot()
        assertTrue("$back in $lowerBar", back.top >= lowerBar.top && back.right <= slider.left)
        assertEquals(slider, button("Page").getUnclippedBoundsInRoot())
        compose.press("Back to page 12")
        awaitPages("Pages 12 and 13 of 64")
    }

    @Test
    fun anEnlargedPageHasNoSizeThatIsChosenAndTheChosenOneLeadsBack() {
        open()
        compose.press("View")
        compose.onNodeWithText("Fit page").assertIsSelected()
        reading.zoomTo(1.56)
        compose.await("Size, 156\u00a0%")
        for (size in listOf("Fit page", "Fit width")) compose.onNodeWithText(size).assertIsNotSelected()
        compose.onNodeWithText("Fit page").performScrollTo().performClick()
        assertEquals("""{"fit":"page"}""", core.last("reading.setView"))
        compose.onNodeWithText("Inverted, photos too").assertExists()
    }

    private fun TouchInjectionScope.swipeFromTheEdge(ends: () -> Unit) {
        down(centerRight.copy(x = right - 20.dp.toPx()))
        repeat(4) { moveBy(Offset(-40.dp.toPx(), 0f)) }
        ends()
    }

    @Test
    fun aSwipeFromAnEdgeIsForTheCoreAndOneThatAndroidTakesIsTakenBack() {
        open()
        letControlsRest()
        pages("Page 12 of 64").performTouchInput { swipeFromTheEdge { up() } }
        assertEquals(listOf("down", "move", "move", "move", "move", "up"), phases())
        assertTrue("in dp", core.last("reading.touch")!!.contains(""""x":231."""))
        pages("Page 12 of 64").performTouchInput { swipeFromTheEdge { cancel() } }
        assertEquals("cancel", phases().last())
        assertEquals(null, core.last("reading.press"))
    }

    @Test
    fun theCoreHearsOfEachOfTwoFingers() {
        open()
        letControlsRest()
        pages("Page 12 of 64").performTouchInput {
            down(1, center)
            down(2, centerRight.copy(x = right - 10.dp.toPx()))
            up(2)
            up(1)
        }
        assertEquals("The second finger is no tap at the edge.", listOf("down", "down", "up", "up"), phases())
    }

    @Test
    fun theControlsGoByThemselvesAndComeBackWithATap() {
        open()
        assertTrue(isThere("Next page"))
        letControlsRest()
        assertFalse(isThere("Next page"))
        reading.tap()
        compose.waitForIdle()
        assertTrue(isThere("Next page"))
        reading.tap()
        compose.waitForIdle()
        assertFalse(isThere("Next page"))
    }

    @Test
    fun aFingerOnTheControlsKeepsThemThere() {
        open()
        for (button in listOf("Bookmark page 12", "Remove the bookmark of page 12", "Bookmark page 12")) {
            compose.mainClock.advanceTimeBy(1_500)
            compose.press(button)
        }
        assertTrue(isThere("View"))
    }

    @Test
    fun aMouseThatRestsOnAControlKeepsThemThere() {
        open()
        button("View").performMouseInput { moveTo(center) }
        letControlsRest()
        letControlsRest()
        assertTrue(isThere("View"))
        pages("Page 12 of 64").performMouseInput { moveTo(center) }
        letControlsRest()
        assertFalse(isThere("View"))
    }

    /** Whether the button for a turn is drawn, which is dark, over the white edge of the page. */
    private fun isSeen(name: String): Boolean {
        compose.waitForIdle()
        val place = button(name).fetchSemanticsNode().boundsInRoot
        val window = compose.activity.window.decorView.width
        val edge = if (place.center.x < window / 2) place.left + 6 else place.right - 6
        fun isWhite(y: Int) = compose.pictureOfTop().getPixel(edge.toInt(), y) == Color.WHITE
        compose.waitUntil("the page", 10_000) {
            shadowOf(Looper.getMainLooper()).idle()
            isWhite(place.top.toInt() - 20)
        }
        return !isWhite(place.center.y.toInt())
    }

    @Test
    fun aFingerFindsThePageInThePlaceOfTheButtonsThatTurn() {
        reading.controlsRest = 3_600_000
        open()
        for (name in listOf("Previous page", "Next page")) {
            val place = button(name).fetchSemanticsNode().boundsInRoot
            pages("Page 12 of 64").performTouchInput { click(place.center) }
        }
        assertEquals("Both are for the core.", listOf("down", "up", "down", "up"), phases())
        assertEquals(null, core.last("reading.turn"))
    }

    @Test
    fun aButtonThatTurnsShowsForTheFocusAndForAMouseAtItsSide() {
        reading.controlsRest = 3_600_000
        open()
        assertEquals(listOf(false, false), listOf("Previous page", "Next page").map(::isSeen))
        button("Next page").performSemanticsAction(SemanticsActions.RequestFocus)
        assertEquals(listOf(false, true), listOf("Previous page", "Next page").map(::isSeen))
        button("Next page").performKeyInput { pressKey(Key.Enter) }
        awaitPages("Page 13 of 64")
        pages("Page 13 of 64").performMouseInput { moveTo(centerLeft + Offset(20f, 0f)) }
        compose.waitForIdle()
        assertTrue(isSeen("Previous page"))
        button("Previous page").performMouseInput { click(center) }
        awaitPages("Page 12 of 64")
        assertEquals("The press is not one on the page.", emptyList<String>(), phases())
    }

    @Test
    fun theControlsStayWhileAScreenReaderIsOn() {
        compose.activity.turnOnScreenReader()
        open()
        letControlsRest()
        letControlsRest()
        pages("Page 12 of 64").assert(SemanticsMatcher.expectValue(SemanticsProperties.LiveRegion, LiveRegionMode.Polite))
        compose.onNodeWithContentDescription("Next page").performSemanticsAction(SemanticsActions.OnClick)
        awaitPages("Page 13 of 64")
        compose.onNodeWithContentDescription("Page").performSemanticsAction(SemanticsActions.SetProgress) { assertTrue(it(0f)) }
        awaitPages("Page 1 of 64")
        compose.onNodeWithContentDescription("Previous page").assertIsNotEnabled()
        compose.onNodeWithContentDescription("Next page").assertIsEnabled()
    }

    @Test
    fun theFieldAndTheButtonsHaveRoomForLargeText() {
        compose.activity.turnOnScreenReader()
        open(textSize = 2f)
        for (label in listOf("Previous page", "Next page", "Page", "Page number")) compose.onNodeWithContentDescription(label).assertIsDisplayed()
        compose.onNodeWithText("of 64").assertIsDisplayed()
    }

    @Test
    @Config(qualifiers = "w360dp-h640dp-hdpi")
    fun theUpperBarOfANarrowPhoneKeepsOneRow() {
        compose.activity.turnOnScreenReader()
        open(textSize = 2f)
        val controls = listOf("Back", "Bookmark page 12", "Pages and bookmarks", "View").map {
            compose.onNodeWithContentDescription(it).assertIsDisplayed().assertWidthIsAtLeast(48.dp).assertHeightIsAtLeast(48.dp).getUnclippedBoundsInRoot()
        }
        assertEquals("in one row", 1, controls.map { it.top }.distinct().size)
        assertTrue("beside each other", controls.zipWithNext().all { (one, next) -> one.right <= next.left })
        val name = compose.onNodeWithText("Harbour Weekly").getUnclippedBoundsInRoot()
        assertTrue("with a part of the name", name.right - name.left > 80.dp)
    }

    private val field get() = compose.onNode(hasSetTextAction())

    private fun type(page: String) {
        field.performClick()
        field.performTextClearance()
        field.performTextInput(page)
    }

    @Test
    fun aPageIsOpenedByItsNumber() {
        open()
        field.assertTextContains("12")
        type("40")
        // Nobody types a number in three seconds.
        letControlsRest()
        field.performImeAction()
        awaitPages("Page 40 of 64")
        compose.waitForIdle()
        field.assertTextContains("40")

        type("7")
        pages("Page 40 of 64").performTouchInput { click(center) }
        awaitPages("Page 7 of 64")
    }

    @Test
    fun theFieldTellsThePageUnderTheSlider() {
        compose.activity.turnOnScreenReader()
        open()
        val slider = compose.onNodeWithContentDescription("Page")
        slider.performTouchInput {
            down(center)
            moveTo(centerRight)
        }
        field.assertTextContains("64")
        slider.assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Page 64 of 64"))
        assertEquals(null, core.last("reading.goTo"))
        slider.performTouchInput { up() }
        awaitPages("Page 64 of 64")
    }

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun aPairIsOneStepOfTheSliderAndOneNameInTheField() {
        compose.activity.turnOnScreenReader()
        open(shown = "Pages 12 and 13 of 64")
        field.assertTextContains("12–13")
        val slider = compose.onNodeWithContentDescription("Page")
        slider.performSemanticsAction(SemanticsActions.RequestFocus)
        slider.performKeyInput { pressKey(Key.DirectionRight) }
        awaitPages("Pages 14 and 15 of 64")
        assertEquals("""{"step":8}""", core.last("reading.goTo"))
        slider.performTouchInput {
            down(center)
            // Page 64 stands alone there, and the pair before it is one step away.
            moveTo(centerRight - Offset(width / 32f, 0f))
        }
        compose.waitUntil("the pair under the finger", 10_000) { "62–63" in field.fetchSemanticsNode().config[SemanticsProperties.EditableText].text }
        slider.assert(SemanticsMatcher.expectValue(SemanticsProperties.StateDescription, "Pages 62 and 63 of 64"))
        slider.performTouchInput { up() }
        awaitPages("Pages 62 and 63 of 64")
        type("20")
        pages("Pages 62 and 63 of 64").performTouchInput { click(center) }
        awaitPages("Pages 20 and 21 of 64")
        assertEquals("A typed number still means one page.", """{"page":20}""", core.last("reading.goTo"))
    }

    @Test
    fun theLastEntryOfTheViewTellsWhatAFingerCanDo() {
        open()
        compose.press("View")
        compose.onNodeWithText("Help").performScrollTo()
        compose.press("Help")
        assertEquals("""{"kind":"magazine","twoPages":false}""", core.last("reader.gestures"))
        compose.await("Reading by touch")
        compose.onNode(hasText("Double tap on a column") and hasText("Fit it to the window, and go back")).assertIsDisplayed()
        compose.onNodeWithText("Two where they fit").assertDoesNotExist()
        compose.pressKey(KeyEvent.KEYCODE_ESCAPE)
        compose.awaitGone("Reading by touch")
        compose.onNodeWithText("Two where they fit").assertDoesNotExist()
    }

    @Test
    fun aPageThatFailedSaysSoInItsPlaceAndIsReadAgain() {
        reading.failed += 12
        open()
        letControlsRest()
        compose.await("This page could not be loaded.")
        compose.press("Retry page 12")
        awaitCall("reading.retryPage", """{"page":12}""")
        compose.awaitGone("This page could not be loaded.")
        assertEquals("The press is not one on the page.", emptyList<String>(), phases())
    }

    private fun countOf(text: String) = compose.onAllNodes(hasText(text)).fetchSemanticsNodes().size

    @Test
    @Config(qualifiers = "w1280dp-h800dp-land-mdpi")
    fun twoPagesThatFailedSaySoOnceAndAreReadAgainTogether() {
        reading.failed += 12..13
        open(shown = "Pages 12 and 13 of 64")
        letControlsRest()
        compose.await("These pages could not be loaded.")
        assertEquals(1, countOf("Retry"))
        compose.press("Retry pages 12 and 13")
        awaitCall("reading.retryShown", "{}")
        compose.awaitGone("These pages could not be loaded.")

        // One of two says so in its own place.
        reading.failed += 13
        core.changed()
        compose.await("This page could not be loaded.")
        val message = compose.onNodeWithText("This page could not be loaded.").getUnclippedBoundsInRoot()
        assertTrue("${message.left}", message.left > 640.dp)
        compose.press("Retry page 13")
        awaitCall("reading.retryPage", """{"page":13}""")
    }

    /** The widths of page 12 that the core was asked for, in their order. */
    private fun widths() = core.calls.filter { it.startsWith("reading.picture ") && "\"page\":12" in it }.map { it.substringAfter("\"width\":").substringBefore('}') }.distinct()

    @Test
    fun aPageThatIsBeingDrawnSaysSoUntilItsSmallPictureIsThere() {
        reading.undrawn[12] = false
        open()
        compose.onNodeWithText("Drawing page 12…").assert(SemanticsMatcher.expectValue(SemanticsProperties.LiveRegion, LiveRegionMode.Polite))
        assertEquals(emptyList<String>(), widths())

        reading.undrawn[12] = true
        core.changed()
        compose.awaitGone("Drawing page 12…")
        compose.waitUntil(5_000) { widths() == listOf("240") }
        reading.undrawn.clear()
        core.changed()
        compose.waitUntil(5_000) { widths() == listOf("240", "1600") }
    }

    @Test
    fun theSmallPictureStaysUntilTheUsualOneCanBeDrawn() {
        reading.undrawn[12] = true
        val pageOf = core.pageOf
        open()
        fun isBlank(): Boolean {
            shadowOf(Looper.getMainLooper()).idle()
            val window = compose.pictureOfTop()
            // The picture over the headline has a color of its own, as no empty place does.
            val color = window.getPixel(window.width / 2, window.height / 4)
            return Color.red(color) == Color.green(color) && Color.green(color) == Color.blue(color)
        }
        compose.waitUntil("the small picture", 10_000) { !isBlank() }

        // The core has the usual one, which the app has yet to make ready.
        core.pageOf = { page, width -> if (page == 12 && width == 1600) null else pageOf(page, width) }
        reading.undrawn.clear()
        core.changed()
        compose.waitUntil(5_000) { widths() == listOf("240", "1600") }
        assertFalse("The small one is still there.", isBlank())
    }

    @Test
    fun anIssueThatCannotBeOpenedSaysWhy() {
        reading.problems["harbour-53"] = "File not available"
        compose.setContent { app.Content() }
        compose.press("Reading")
        compose.press("Harbour Weekly")
        compose.await("Harbour Weekly, 31 December 2026")
        compose.onNodeWithText("File not available").assertIsDisplayed()
        compose.press("Try again")
        assertEquals("reading.reader retry", core.calls.last { it.endsWith("retry") })

        reading.problems["harbour-53"] = "Protected by a password"
        core.changed()
        compose.await("Protected by a password")
        compose.onNodeWithText("Try again").assertDoesNotExist()
        compose.press("Back")
        compose.await("Continue reading")
    }

    @Test
    fun theKeysReadOnAndSpaceDoesNotStopTheMusic() {
        core.showSong()
        open()
        pages("Page 12 of 64").assertIsFocused()
        val space = KeyEvent(KeyEvent.ACTION_DOWN, KeyEvent.KEYCODE_SPACE)
        assertFalse(app.grethe.takes(space, null))
        val meanings = listOf(
            Key.Spacebar to "pageDown", Key.PageUp to "pageUp", Key.DirectionRight to "right", Key.DirectionLeft to "left", Key.DirectionDown to "down",
            Key.DirectionUp to "up", Key.MoveHome to "home", Key.MoveEnd to "end", Key.Equals to "zoomIn", Key.Minus to "zoomOut", Key.Zero to "zoomReset",
        )
        for ((key, name) in meanings) {
            compose.onRoot().performKeyInput { pressKey(key) }
            awaitCall("reading.press", """{"key":"$name"}""")
        }
        assertEquals("Letting go means nothing.", meanings.size, core.calls.count { it.startsWith("reading.press ") })

        back()
        compose.await("Continue reading")
        assertTrue(app.grethe.takes(space, null))
    }

    @Test
    fun thePositionGoesOutWhenTheAppIsLeftAndTheIssueStaysOpen() {
        open()
        compose.activityRule.scenario.moveToState(Lifecycle.State.CREATED)
        assertEquals("reading.reader hide", core.calls.last { it.startsWith("reading.reader ") })
        assertTrue(isReading())
        reading.page = 14
        compose.activityRule.scenario.moveToState(Lifecycle.State.RESUMED)
        core.changed()
        awaitPages("Page 14 of 64")
        assertEquals("It was opened once.", 1, core.followed.count { it == "reading.reader" })
        compose.onNode(hasText("Reading") and isSelectable()).assertDoesNotExist()
    }
}
