package app.baander.design

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNull
import org.junit.Test

/** How wide the columns are in which buttons stand below each other. */
class EvenColumnsTest {
    @Test
    fun theyAreEvenWhereTheirWordsHaveRoom() {
        assertEquals(listOf(100, 100, 100), columnsOf(listOf(40, 90, 100), 3, 300))
        assertEquals(listOf(150, 150), columnsOf(listOf(40, 90, 150, 20), 2, 300))
    }

    @Test
    fun oneThatNeedsMoreGrowsAndTheOthersShareTheRest() {
        assertEquals(listOf(160, 70, 70), columnsOf(listOf(160, 50, 20), 3, 300))
        // The widest button of a column counts, and giving way can make another one too small for an even share.
        assertEquals(listOf(200, 60, 40), columnsOf(listOf(20, 60, 30, 200, 10, 40), 3, 300))
    }

    @Test
    fun withoutRoomForTheWordsThereAreNone() {
        assertNull(columnsOf(listOf(160, 150, 20), 3, 300))
    }
}
