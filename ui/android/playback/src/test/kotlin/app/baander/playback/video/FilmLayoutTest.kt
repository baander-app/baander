package app.baander.playback.video

import android.graphics.Bitmap
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.media3.common.text.Cue
import androidx.test.ext.junit.runners.AndroidJUnit4
import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith

@RunWith(AndroidJUnit4::class)
class FilmLayoutTest {
    private val phone = IntSize(1000, 2000)
    private val tv = IntSize(1920, 1080)

    /** A subtitle of 480 by 60 at 720, 900 on a plane of this size. */
    private fun bar(planeWidth: Int = 1920, planeHeight: Int = 1080, y: Int = 900) = Cue.Builder()
        .setBitmap(Bitmap.createBitmap(480, 60, Bitmap.Config.ARGB_8888)).setPosition(720f / planeWidth).setPositionAnchor(Cue.ANCHOR_TYPE_START)
        .setLine(y / planeHeight.toFloat(), Cue.LINE_TYPE_FRACTION).setLineAnchor(Cue.ANCHOR_TYPE_START)
        .setSize(480f / planeWidth).setBitmapHeight(60f / planeHeight).build()

    @Test
    fun `the picture keeps its shape in the middle of the space`() {
        assertEquals(IntRect(0, 718, 1000, 1281), pictureIn(phone, 16 / 9f))
        assertEquals(IntRect(240, 0, 1680, 1080), pictureIn(tv, 4 / 3f))
        assertEquals("Nobody knows it yet.", IntRect(0, 0, 1920, 1080), pictureIn(tv, null))
    }

    @Test
    fun `a subtitle of pictures has its place on the disc's picture`() {
        assertEquals(IntRect(720, 900, 1200, 960), boundsOf(bar(), pictureIn(tv, 16 / 9f), tv))
        // On the upright phone the picture is 1000 wide.
        assertEquals(IntRect(375, 1187, 625, 1218), boundsOf(bar(), pictureIn(phone, 16 / 9f), phone))
    }

    @Test
    fun `it stays on the bar that was cut off the film, as far as there is one`() {
        val wide = pictureIn(tv, 2.4f)
        assertEquals(IntRect(0, 140, 1920, 940), wide)
        assertEquals(IntRect(720, 1000, 1200, 1060), boundsOf(bar(y = 1000), wide, tv))
        // A film of 4 to 3 has lost the bars at its sides.
        assertEquals(IntRect(720, 900, 1200, 960), boundsOf(bar(), pictureIn(tv, 4 / 3f), tv))
        // Without room for the bar it moves onto the picture.
        val space = IntSize(1920, 800)
        assertEquals(IntRect(720, 740, 1200, 800), boundsOf(bar(y = 1000), pictureIn(space, 2.4f), space))
    }

    @Test
    fun `that of a DVD is stretched as its picture is`() {
        val dvd = bar(planeWidth = 720 * 2, planeHeight = 480 * 2)
        assertEquals("A plane of 1440 by 960 has square pixels.", 640, boundsOf(dvd, pictureIn(tv, 16 / 9f), tv).width)
        val cue = Cue.Builder().setBitmap(Bitmap.createBitmap(360, 48, Bitmap.Config.ARGB_8888)).setPosition(0.25f)
            .setPositionAnchor(Cue.ANCHOR_TYPE_START).setLine(0.8f, Cue.LINE_TYPE_FRACTION).setLineAnchor(Cue.ANCHOR_TYPE_START)
            .setSize(0.5f).setBitmapHeight(0.1f).build()
        assertEquals(IntRect(480, 864, 1440, 972), boundsOf(cue, pictureIn(tv, 16 / 9f), tv))
    }

    private fun text(line: Float, type: Int) = Cue.Builder().setText("Two\nlines").setLine(line, type).build()

    @Test
    fun `a text without a height stands at the bottom, others where they say`() {
        assertTrue(isStacked(Cue.Builder().setText("Text").build()))
        assertTrue(isStacked(text(-2f, Cue.LINE_TYPE_NUMBER)))
        assertFalse(isStacked(text(0f, Cue.LINE_TYPE_NUMBER)))
        assertFalse(isStacked(text(0.1f, Cue.LINE_TYPE_FRACTION)))
        assertEquals(0.1f, topOf(text(0.1f, Cue.LINE_TYPE_FRACTION), 100, 1000), 0.001f)
        assertEquals("The third line, each being 50 high.", 0.1f, topOf(text(2f, Cue.LINE_TYPE_NUMBER), 100, 1000), 0.001f)
    }

    @Test
    fun `a text stays inside the edge`() {
        assertEquals(400, startOf(Cue.DIMEN_UNSET, Cue.TYPE_UNSET, 200, 1000, 50))
        assertEquals(200, startOf(0.2f, Cue.ANCHOR_TYPE_START, 200, 1000, 50))
        assertEquals(600, startOf(0.8f, Cue.ANCHOR_TYPE_END, 200, 1000, 50))
        assertEquals(50, startOf(0f, Cue.ANCHOR_TYPE_START, 200, 1000, 50))
        assertEquals(750, startOf(1f, Cue.ANCHOR_TYPE_START, 200, 1000, 50))
    }
}
