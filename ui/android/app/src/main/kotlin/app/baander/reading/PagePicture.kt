package app.baander.reading

import android.graphics.Bitmap
import android.graphics.ImageDecoder
import androidx.compose.ui.graphics.FilterQuality
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntSize
import java.nio.ByteBuffer
import kotlin.math.roundToInt
import kotlin.math.sqrt

/** The height of a texture that the graphics chips of supported devices take. A higher bitmap is drawn as nothing. */
private const val TEXTURE = 4_096

/** 64 MB. The largest page of a magazine has half as many, and three sheets can be there at once. */
private const val MOST_PIXELS = 16_000_000

/** The picture of a page in [parts] below each other, because a page of a comic can be a long strip. */
internal class PagePicture(val parts: List<ImageBitmap>) {
    private val height = parts.sumOf { it.height }

    /** Each part begins at the pixel where the one above it ends. */
    fun drawOn(scope: DrawScope, paper: Paper) = with(scope) {
        val place = IntSize(size.width.roundToInt(), size.height.roundToInt())
        var above = 0
        for (part in parts) {
            val top = (above.toLong() * place.height / height).toInt()
            above += part.height
            val bottom = (above.toLong() * place.height / height).toInt()
            drawImage(
                part, dstOffset = IntOffset(0, top), dstSize = IntSize(place.width, bottom - top), colorFilter = paper.filter, filterQuality = FilterQuality.Low,
            )
        }
    }

    companion object {
        /** Throws an IOException when the [bytes] are no picture. */
        fun of(bytes: ByteArray, place: IntSize): PagePicture {
            val whole = ImageDecoder.decodeBitmap(ImageDecoder.createSource(ByteBuffer.wrap(bytes))) { decoder, picture, _ ->
                val size = decodedSize(IntSize(picture.size.width, picture.size.height), place)
                if (size.width < picture.size.width) decoder.setTargetSize(size.width, size.height)
                // A bitmap in the memory of the graphics chip cannot be cut.
                if (size.height > TEXTURE) decoder.allocator = ImageDecoder.ALLOCATOR_SOFTWARE
            }
            if (whole.height <= TEXTURE) return PagePicture(listOf(whole.asImageBitmap()))
            val parts = (0..<whole.height step TEXTURE).map { top ->
                Bitmap.createBitmap(whole, 0, top, whole.width, minOf(TEXTURE, whole.height - top)).asImageBitmap()
            }
            whole.recycle()
            return PagePicture(parts)
        }
    }
}

/** The size in which a [picture] is decoded for its [place]: neither larger than it is nor than the place, and within [MOST_PIXELS]. */
internal fun decodedSize(picture: IntSize, place: IntSize): IntSize {
    val wanted = if (place.width < picture.width) place else picture
    val share = sqrt(MOST_PIXELS / (wanted.width.toDouble() * wanted.height))
    return if (share >= 1) wanted else IntSize((wanted.width * share).toInt().coerceAtLeast(1), (wanted.height * share).toInt())
}
