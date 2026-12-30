package app.baander.reading

import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.dp
import org.junit.Assert.assertEquals
import org.junit.Test

/** Where the ribbon of a bookmarked page hangs, on a screen with two pixels to a dp. It is 20 dp wide and 12 from the edge. */
class RibbonTest {
    private fun place(page: IntRect, isLeft: Boolean = false, covered: Int = 0) = Density(2f).ribbonOf(page, width = 800f, isLeft, covered.dp)

    @Test
    fun itHangsInTheOuterUpperCornerOfItsPage() {
        assertEquals("alone", Offset(736f, 180f), place(IntRect(0, 180, 800, 1220)))
        assertEquals("the left one of a pair", Offset(124f, 0f), place(IntRect(100, 0, 400, 400), isLeft = true))
        assertEquals("the right one of a pair", Offset(636f, 0f), place(IntRect(400, 0, 700, 400)))
    }

    @Test
    fun itStaysInsideThePartOfALargerPageThatCanBeSeen() {
        assertEquals(Offset(736f, 0f), place(IntRect(-400, -900, 2000, 3000)))
        assertEquals("below the bar over the pages", Offset(736f, 104f), place(IntRect(-400, -900, 2000, 3000), covered = 52))
        assertEquals("and not lower than a page that is below the bar", Offset(736f, 180f), place(IntRect(0, 180, 800, 1220), covered = 52))
    }

    @Test
    fun aPageThatIsNearlyOutOfSightHasNone() {
        assertEquals(null, place(IntRect(720, 0, 3000, 3000)))
        assertEquals(null, place(IntRect(-3000, 0, 80, 3000), isLeft = true))
        assertEquals(Offset(736f, 0f), place(IntRect(712, 0, 3000, 3000)))
    }
}
