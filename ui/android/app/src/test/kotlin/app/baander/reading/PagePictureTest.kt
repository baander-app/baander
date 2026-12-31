package app.baander.reading

import android.graphics.Bitmap
import android.graphics.Canvas
import android.graphics.Color
import android.graphics.Paint
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asAndroidBitmap
import androidx.compose.ui.graphics.drawscope.CanvasDrawScope
import androidx.compose.ui.unit.Density
import androidx.compose.ui.unit.IntSize
import androidx.compose.ui.unit.LayoutDirection
import androidx.compose.ui.unit.toSize
import java.io.ByteArrayOutputStream
import org.junit.Assert.assertEquals
import org.junit.Assert.assertTrue
import org.junit.Test
import org.junit.runner.RunWith
import org.robolectric.RobolectricTestRunner

/** The pictures of pages in the sizes that a screen can show. A graphics chip shows nothing of one that is too high for it. */
@RunWith(RobolectricTestRunner::class)
class PagePictureTest {
    private val colors = listOf(Color.RED, Color.GREEN, Color.BLUE, Color.BLACK)

    /** Stripes of one height below each other, one in each color. */
    private fun stripes(width: Int, height: Int): ByteArray {
        val picture = Bitmap.createBitmap(width, height, Bitmap.Config.ARGB_8888)
        val each = height.toFloat() / colors.size
        with(Canvas(picture)) { colors.forEachIndexed { index, it -> drawRect(0f, index * each, width.toFloat(), (index + 1) * each, Paint().apply { color = it }) } }
        return ByteArrayOutputStream().also { picture.compress(Bitmap.CompressFormat.PNG, 100, it) }.toByteArray()
    }

    private fun drawn(picture: PagePicture, place: IntSize): Bitmap {
        val seen = ImageBitmap(place.width, place.height)
        CanvasDrawScope().draw(Density(1f), LayoutDirection.Ltr, androidx.compose.ui.graphics.Canvas(seen), place.toSize()) { drawPage(picture, Paper.Printed) }
        return seen.asAndroidBitmap()
    }

    @Test
    fun aLongStripIsInPartsThatAGraphicsChipTakes() {
        val picture = PagePicture.of(stripes(100, 9_000), IntSize(200, 18_000))
        assertEquals(listOf(4_096, 4_096, 808), picture.parts.map { it.height })
        assertTrue(picture.parts.all { it.width == 100 })
    }

    @Test
    fun thePartsStandBelowEachOtherWithoutAGap() {
        val seen = drawn(PagePicture.of(stripes(100, 9_000), IntSize(200, 18_000)), IntSize(10, 1_001))
        for (y in 0..<1_001) assertEquals("line $y", 255, Color.alpha(seen.getPixel(5, y)))
        assertEquals(colors, listOf(125, 375, 625, 875).map { seen.getPixel(5, it) })
    }

    @Test
    fun anyOtherPageIsOnePictureInTheSizeOfItsPlace() {
        val page = stripes(600, 800)
        assertEquals(listOf(IntSize(300, 400)), PagePicture.of(page, IntSize(300, 400)).parts.map { IntSize(it.width, it.height) })
        assertEquals("never larger than it came", listOf(IntSize(600, 800)), PagePicture.of(page, IntSize(1_200, 1_600)).parts.map { IntSize(it.width, it.height) })
    }

    @Test
    fun aPictureTakesNoMoreMemoryThanThereIs() {
        val size = decodedSize(IntSize(1_200, 24_000), IntSize(2_560, 51_200))
        assertTrue("$size", size.width * size.height <= 16_000_000)
        assertEquals("in its proportions", 20f, size.height.toFloat() / size.width, 0.05f)
        assertEquals("the largest one of a magazine as it is", IntSize(2_400, 3_394), decodedSize(IntSize(2_400, 3_394), IntSize(4_000, 5_657)))
    }
}
