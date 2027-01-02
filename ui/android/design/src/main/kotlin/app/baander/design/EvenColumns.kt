package app.baander.design

import androidx.compose.runtime.Composable
import androidx.compose.ui.Modifier
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.unit.Constraints
import androidx.compose.ui.unit.dp
import kotlin.math.max

/**
 * Buttons that belong together in even columns: three, six and so on in rows of three, and every other number in rows of two. A
 * column grows where its words need more, and there are fewer of them where the words have no room otherwise.
 */
@Composable
fun EvenColumns(modifier: Modifier = Modifier, buttons: @Composable () -> Unit) = Layout(buttons, modifier) { all, room ->
    val gap = 8.dp.roundToPx()
    val needed = all.map { it.maxIntrinsicWidth(Constraints.Infinity) }
    val wanted = if (all.size % 3 == 0) 3 else 2
    val columns = (wanted downTo 2).firstNotNullOfOrNull { count -> columnsOf(needed, count, room.maxWidth - gap * (count - 1)) } ?: listOf(room.maxWidth)
    val rows = all.mapIndexed { index, button -> button.measure(Constraints(minWidth = columns[index % columns.size], maxWidth = columns[index % columns.size])) }.chunked(columns.size)
    val heights = rows.map { row -> row.maxOf { it.height } }
    layout(room.maxWidth, heights.sum() + gap * max(0, rows.size - 1)) {
        var top = 0
        for ((row, height) in rows.zip(heights)) {
            var left = 0
            for ((button, width) in row.zip(columns)) {
                button.placeRelative(left, top + (height - button.height) / 2)
                left += width + gap
            }
            top += height + gap
        }
    }
}

/** So many columns that share the [room] evenly but for those whose words [need][needed] more. Null when they have no room. */
internal fun columnsOf(needed: List<Int>, count: Int, room: Int): List<Int>? {
    val least = List(count) { column -> needed.filterIndexed { index, _ -> index % count == column }.maxOrNull() ?: 0 }
    if (least.sum() > room) return null
    // Whoever needs more than an even share gets that, and leaves the others less to share.
    val large = mutableSetOf<Int>()
    while (true) {
        val share = (room - large.sumOf { least[it] }) / (count - large.size)
        if (!large.addAll(least.indices.filter { it !in large && least[it] > share })) return least.indices.map { if (it in large) least[it] else share }
    }
}
