package app.baander.reading

import androidx.activity.ComponentActivity
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.semantics.SemanticsProperties
import androidx.compose.ui.test.SemanticsMatcher
import androidx.compose.ui.test.assertIsDisplayed
import androidx.compose.ui.test.click
import androidx.compose.ui.test.junit4.createAndroidComposeRule
import androidx.compose.ui.test.onNodeWithText
import androidx.compose.ui.test.performTouchInput
import androidx.compose.ui.test.swipeUp
import app.baander.press
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Rule
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner
import org.robolectric.annotation.Config

/** Pages that scroll one below the other. A page is 582.7 dp high and the gap below it 8, so page 12 begins at 6,497.4. */
@RunWith(RobolectricTestRunner::class)
@Config(qualifiers = "w412dp-h892dp-hdpi")
class ReaderStripTest {
    @get:Rule
    val compose = createAndroidComposeRule<ComponentActivity>()

    private val issue = OpenIssue(compose)
    private val core = issue.core

    private fun openScrolled(shown: String = "Page 12 of 64") {
        issue.reading.view["layout"] = "scroll"
        issue.open(shown)
        compose.waitForIdle()
    }

    private fun tops() = core.calls.filter { it.startsWith("reading.scrolled ") }.map { it.substringAfter("\"top\":").substringBefore('}').toFloat() }

    @Test
    fun theChoiceStandsWithThoseOfThePagesAndLeavesNoSizeToChoose() {
        issue.open()
        assertTrue(core.following.any { it.startsWith("reading.reader ") && "\"scrolls\":true" in it })
        compose.press("View")
        compose.press("Scroll")
        assertEquals("""{"layout":"scroll"}""", core.last("reading.setView"))
        compose.onNodeWithText("Fit page").assertDoesNotExist()
    }

    @Test
    fun aFingerMovesThePagesAndTheCoreHearsWhereTheyStand() {
        openScrolled()
        issue.pages("Page 12 of 64").performTouchInput {
            down(center)
            repeat(10) { moveBy(Offset(0f, -40.dpx)) }
        }
        compose.mainClock.advanceTimeBy(500)
        assertEquals("The core no longer waits for a tap or a word.", listOf("down", "cancel"), issue.phases())
        val before = issue.told()!!.y
        // It took the slop to find out that the finger moves the pages.
        assertEquals(6_497f + 400 - 40, before, 45f)
        issue.pages("Page 13 of 64").performTouchInput { up() }
    }

    @Test
    fun aThrowGoesOnAndTheLastPlaceIsToldToo() {
        openScrolled()
        issue.pages("Page 12 of 64").performTouchInput { swipeUp(centerY + 150, centerY - 150, durationMillis = 80) }
        compose.mainClock.advanceTimeBy(5_000)
        compose.waitForIdle()
        val tops = tops()
        assertTrue("The finger alone would have gone 200 dp: $tops", tops.last() > 6_497 + 400)
        assertEquals("It only goes on.", tops.sorted(), tops)
        // The finger and its throw take less than two seconds and a half.
        assertTrue("About ten in a second: ${tops.size}", tops.size in 3..30)
        assertEquals("Nobody has turned a page.", null, core.last("reading.press"))
    }

    @Test
    fun aFingerThatHoldsAThrowMeansNothingElse() {
        openScrolled()
        compose.mainClock.autoAdvance = false
        issue.pages("Page 12 of 64").performTouchInput { swipeUp(centerY + 150, centerY - 150, durationMillis = 80) }
        compose.mainClock.advanceTimeBy(150)
        val told = issue.phases()
        issue.pages(shown()).performTouchInput { click(center) }
        assertEquals("The bars do not come for it.", told, issue.phases())
        val top = tops().last()
        compose.mainClock.advanceTimeBy(2_000)
        assertEquals("The pages stand still.", top, tops().last(), 0.01f)
        issue.pages(shown()).performTouchInput { click(center) }
        assertEquals(told + listOf("down", "up"), issue.phases())
    }

    private fun shown() = "Page ${issue.reading.page} of 64"

    @Test
    fun whereTheCoreGoesTheWindowFollowsAndSaysNothing() {
        openScrolled()
        compose.press("Pages and bookmarks")
        compose.press("Page 14")
        issue.awaitPages("Page 14 of 64")
        compose.onNodeWithText("${SampleReading.headlineOf(14)}.", substring = true).assertIsDisplayed()
        assertEquals("The core knows where it went.", emptyList<Float>(), tops())
        issue.pages("Page 14 of 64").performTouchInput {
            down(center)
            moveBy(Offset(0f, 100.dpx))
            moveBy(Offset(0f, 100.dpx))
            up()
        }
        compose.mainClock.advanceTimeBy(3_000)
        assertTrue("From there on: ${tops()}", tops().first() in 7_400f..7_700f)
    }

    @Test
    fun theWindowMovesToAPageOnlyWhereTheCoreSaysSo() {
        openScrolled()
        compose.mainClock.autoAdvance = false
        fun moved() = compose.onNode(SemanticsMatcher.keyIsDefined(SemanticsProperties.VerticalScrollAxisRange)).fetchSemanticsNode().config[SemanticsProperties.VerticalScrollAxisRange].value() / 1.5f
        // The first place after the one where it stood. Its state comes from another thread.
        fun next(): Float {
            val before = moved()
            return generateSequence {
                compose.mainClock.advanceTimeByFrame()
                Thread.sleep(5)
                moved()
            }.take(1_000).first { it != before }
        }
        issue.reading.goTo(14, settles = false)
        assertEquals("It is there at once, as after a turn of the device.", 7_678f, next(), 2f)
        issue.reading.goTo(15, settles = true)
        assertTrue("It is on its way.", next() in 7_679f..8_200f)
        compose.mainClock.advanceTimeBy(500)
        assertEquals(8_269f, moved(), 2f)
    }

    @Test
    fun aSecondFingerMakesItAGestureOfTheCore() {
        openScrolled()
        issue.pages("Page 12 of 64").performTouchInput {
            down(1, center)
            moveBy(1, Offset(0f, -60.dpx))
            moveBy(1, Offset(0f, -60.dpx))
            down(2, center + Offset(100f, 0f))
            moveBy(2, Offset(50f, 0f))
            up(2)
            up(1)
        }
        assertEquals(listOf("down", "cancel", "down", "down", "move", "up", "up"), issue.phases())
    }

    @Test
    fun aFingerThatSelectsWordsMovesNoPage() {
        openScrolled()
        issue.pages("Page 12 of 64").performTouchInput { down(center) }
        issue.reading.select(12, 0..1, isMoving = true)
        compose.waitForIdle()
        issue.pages("Page 12 of 64").performTouchInput { repeat(3) { moveBy(Offset(0f, 40.dpx)) } }
        assertEquals(listOf("down", "move", "move", "move"), issue.phases())
        assertEquals(emptyList<Float>(), tops())
    }

    private val Int.dpx get() = this * compose.activity.resources.displayMetrics.density
}
