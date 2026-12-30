package app.baander.reading

import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntSize
import kotlin.math.round
import org.junit.Assert.assertEquals
import org.junit.Test

/** Where the bar and the handles of selected words stand, on a screen with one pixel to a dp. */
class BarPlaceTest {
    private val density = Density(1f)

    /** The bars of the reader have taken 50 above and 60 below. */
    private val free = Rect(0f, 50f, 400f, 740f)
    private val bar = IntSize(340, 52)

    private fun place(around: Rect, handles: List<Handle> = emptyList(), free: Rect = this.free) = density.placeBar(bar, BarPlace(around, handles, free))

    @Test
    fun itStandsAboveTheWordsAndInTheMiddleOfThem() {
        assertEquals(IntOffset(30, 240), place(Rect(150f, 300f, 250f, 320f)))
    }

    @Test
    fun itStaysInsideTheWindowAtBothSides() {
        assertEquals(IntOffset(8, 240), place(Rect(10f, 300f, 60f, 320f)))
        assertEquals(IntOffset(52, 240), place(Rect(350f, 300f, 395f, 320f)))
        assertEquals("in a window that is narrower than the bar", IntOffset(8, 240), place(Rect(10f, 300f, 60f, 320f), free = Rect(0f, 50f, 300f, 740f)))
    }

    @Test
    fun atTheUpperEdgeItStandsBelowTheWordsAndTheirHandles() {
        val words = Rect(150f, 60f, 250f, 80f)
        assertEquals(IntOffset(30, 88), place(words))
        assertEquals(IntOffset(30, 108), place(words, handles(words)))
    }

    @Test
    fun overAPassageAsLargeAsTheWindowItStandsInTheMiddle() {
        assertEquals(IntOffset(30, 369), place(Rect(10f, 60f, 390f, 730f)))
    }

    @Test
    fun thereIsNoneForWordsThatAreOutOfSight() {
        assertEquals(null, place(Rect(150f, 760f, 250f, 780f)))
        assertEquals(null, place(Rect(-300f, 300f, -20f, 320f)))
    }

    /** Those of a single line of words. */
    private fun handles(words: Rect): List<Handle> {
        val page = Rect(0f, 0f, 400f, 800f)
        fun end(x: Float) = Reader.End(x / page.width, words.top / page.height, words.height / page.height)
        val box = Reader.Box(words.left / page.width, words.top / page.height, words.width / page.width, words.height / page.height)
        val selection = Reader.Selection("words", page = 12, box = box, handles = true, start = end(words.left), end = end(words.right))
        return density.handlesOf(selection, page, free)
    }

    private fun knobs(words: Rect) = handles(words).map { Offset(round(it.knob.x), round(it.knob.y)) }

    @Test
    fun theHandlesHangBesideTheWordsAndBelowTheirLine() {
        assertEquals(listOf(Offset(140f, 330f), Offset(260f, 330f)), knobs(Rect(150f, 300f, 250f, 320f)))
    }

    @Test
    fun theHandlesStayInsideTheWindowAndStandUpAtItsLowerEdge() {
        assertEquals(listOf(Offset(10f, 330f), Offset(390f, 330f)), knobs(Rect(4f, 300f, 398f, 320f)))
        assertEquals(listOf(Offset(140f, 695f), Offset(260f, 695f)), knobs(Rect(150f, 705f, 250f, 725f)))
    }

    @Test
    fun aFingerTakesTheNearestHandleInItsReach() {
        val handles = handles(Rect(195f, 300f, 205f, 320f))
        assertEquals(HandleEnd.Start, density.handleUnder(Offset(199f, 330f), handles)?.end)
        assertEquals(HandleEnd.End, density.handleUnder(Offset(201f, 330f), handles)?.end)
        assertEquals(HandleEnd.End, density.handleUnder(Offset(238f, 353f), handles)?.end)
        assertEquals(null, density.handleUnder(Offset(200f, 290f), handles))
    }
}
