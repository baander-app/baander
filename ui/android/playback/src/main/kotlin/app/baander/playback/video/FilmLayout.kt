package app.baander.playback.video

import androidx.compose.ui.unit.IntOffset
import androidx.compose.ui.unit.IntRect
import androidx.compose.ui.unit.IntSize
import androidx.media3.common.text.Cue
import kotlin.math.roundToInt

/** Where a picture of this [shape] stands in the space: as large as it fits, in the middle. */
internal fun pictureIn(space: IntSize, shape: Float?): IntRect {
    val wanted = shape ?: return IntRect(0, 0, space.width, space.height)
    val width = minOf(space.width.toFloat(), space.height * wanted)
    val size = IntSize(width.roundToInt(), (width / wanted).roundToInt())
    return IntRect(IntOffset((space.width - size.width) / 2, (space.height - size.height) / 2), size)
}

/**
 * Where a subtitle that is a picture stands. It names its place on a plane of its own. That of a Blu-ray disc has the size of
 * the disc's picture, and most films in a library had their black bars cut off afterwards, so the plane can be larger
 * than the picture. A subtitle on a bar stays there when the [space] has one.
 */
internal fun boundsOf(cue: Cue, picture: IntRect, space: IntSize): IntRect {
    val bitmap = checkNotNull(cue.bitmap)
    val planeWidth = bitmap.width / cue.size
    val planeHeight = bitmap.height / cue.bitmapHeight
    // The pixels of a DVD are no squares, and its picture has the same ones.
    val isStretched = planeHeight <= DVD_LINES
    val scale = maxOf(picture.width / planeWidth, picture.height / planeHeight)
    val across = if (isStretched) picture.width / planeWidth else scale
    val down = if (isStretched) picture.height / planeHeight else scale
    val width = (bitmap.width * across).roundToInt()
    val height = (bitmap.height * down).roundToInt()
    // From the middle, which the plane and the picture have in common.
    val left = (picture.left + picture.right) / 2f + (cue.position - 0.5f) * planeWidth * across
    val top = (picture.top + picture.bottom) / 2f + (cue.line - 0.5f) * planeHeight * down
    val place = IntOffset(
        left.roundToInt().coerceIn(0, (space.width - width).coerceAtLeast(0)),
        top.roundToInt().coerceIn(0, (space.height - height).coerceAtLeast(0)),
    )
    return IntRect(place, IntSize(width, height))
}

private const val DVD_LINES = 576.5f

/** A text without a height of its own. It stands at the bottom, above the ones that Media3 has numbered before it. */
internal fun isStacked(cue: Cue) = cue.line == Cue.DIMEN_UNSET || (cue.lineType == Cue.LINE_TYPE_NUMBER && cue.line < 0)

/** As a part of the height. A line that is counted from the top has the height of the text's own lines. */
internal fun topOf(cue: Cue, textHeight: Int, height: Int): Float {
    if (cue.lineType == Cue.LINE_TYPE_FRACTION) return cue.line
    val lines = cue.text.toString().count { it == '\n' } + 1
    return cue.line * textHeight / lines / height
}

/** Where something of this [size] begins that has its anchor at a [part] of the [whole], at least the [edge] inside of it. */
internal fun startOf(part: Float, anchor: Int, size: Int, whole: Int, edge: Int): Int {
    val at = if (part == Cue.DIMEN_UNSET) 0.5f else part
    val before = when {
        part == Cue.DIMEN_UNSET || anchor == Cue.ANCHOR_TYPE_MIDDLE -> size / 2f
        anchor == Cue.ANCHOR_TYPE_END -> size.toFloat()
        else -> 0f
    }
    return (at * whole - before).roundToInt().coerceIn(edge, maxOf(edge, whole - edge - size))
}
