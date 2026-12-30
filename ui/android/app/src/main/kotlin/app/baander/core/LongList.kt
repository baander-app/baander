package app.baander.core

import androidx.compose.runtime.Stable
import androidx.compose.runtime.derivedStateOf
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateMapOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import app.baander.client.ClientFailure
import kotlinx.coroutines.Job
import kotlinx.coroutines.coroutineScope
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

/** How the server finds a part of a list: by its number, or by the mark that ends the part before it. */
enum class PartsBy { Page, Cursor }

/**
 * A list of the server, of any length. The core reads it in parts of [size] rows, and only those around what can be seen
 * are read, followed and kept. The others are rows that are null.
 */
@Stable
class LongList(
    private val core: ClientCore,
    private val name: String,
    private vararg val parameters: Pair<String, Any?>,
    private val by: PartsBy = PartsBy.Page,
    private val size: Int = 100,
) {
    private val parts = mutableStateMapOf<Int, List<Item>>()
    private val problems = mutableStateMapOf<Int, Problem>()

    /** Where a part begins, as the one before it says. The first has no mark. */
    private val marks = mutableStateMapOf<Int, String>()
    private val markReader = Mutex()
    private var attempt by mutableIntStateOf(0)

    /** The rows on the server. Null before its first answer. */
    var total by mutableStateOf<Int?>(null)
        private set

    /** What the core says of the list besides its rows. */
    var value by mutableStateOf<Item?>(null)
        private set

    /** Why a part that is to be seen is missing. */
    val problem: Problem? by derivedStateOf { problems.values.firstOrNull() }

    operator fun get(index: Int): Item? = parts[index / size]?.getOrNull(index % size)

    /** The kept rows around the one at [index], and its place among them. */
    fun around(index: Int): IndexedValue<List<Item>> {
        val part = index / size
        val first = generateSequence(part) { it - 1 }.takeWhile { it in parts }.last()
        val last = generateSequence(part) { it + 1 }.takeWhile { it in parts }.last()
        return IndexedValue(index - first * size, (first..last).flatMap { parts.getValue(it) })
    }

    /** How many rows are kept. */
    val kept: Int get() = parts.values.sumOf { it.size }

    fun retry() {
        attempt++
    }

    /** Follows the parts around the rows that are [visible], for as long as the caller runs. */
    suspend fun follow(visible: Flow<IntRange>): Unit = coroutineScope {
        val running = mutableMapOf<Int, Job>()
        visible.map(::partsAround).distinctUntilChanged().collect { wanted ->
            running.keys.filter { it !in wanted }.forEach { running.remove(it)?.cancel() }
            for (part in parts.keys + problems.keys - wanted) {
                parts -= part
                problems -= part
            }
            for (part in wanted - running.keys) running[part] = launch { followPart(part) }
        }
    }

    /** Half a part more on both sides, so that a scrolling list finds its rows there. */
    private fun partsAround(rows: IntRange): Set<Int> {
        val last = ((total ?: 1) - 1).coerceAtLeast(0) / size
        val from = ((rows.first - size / 2).coerceAtLeast(0) / size).coerceAtMost(last)
        return (from..((rows.last + size / 2) / size).coerceIn(from, last)).toSet()
    }

    private suspend fun followPart(part: Int) {
        snapshotFlow { attempt to marks[part] }.distinctUntilChanged().collectLatest { (_, known) ->
            problems -= part
            if (by == PartsBy.Cursor && part > 0 && known == null) return@collectLatest readMarksTo(part)
            core.watch<Reading>(name, *parameters, "limit" to size, *placeOf(part)).failing { Reading(failure = it) }.collect { show(part, it) }
        }
    }

    private fun show(part: Int, reading: Reading) {
        if (reading.loading) return
        val failure = reading.failure
        if (failure != null) {
            problems[part] = failure
            return
        }
        problems -= part
        parts[part] = reading.rows
        total = reading.total
        value = reading.value
        remember(part + 1, reading)
    }

    private fun placeOf(part: Int): Array<Pair<String, Any?>> = when {
        part == 0 -> emptyArray()
        by == PartsBy.Page -> arrayOf("page" to part + 1)
        else -> arrayOf("cursor" to marks[part])
    }

    private fun remember(part: Int, before: Reading) {
        val mark = before.value?.text("next_cursor").orEmpty()
        if (mark.isEmpty()) marks -= part else marks[part] = mark
    }

    /** Somebody has scrolled further than the marks are known. The rows in between are not kept. */
    private suspend fun readMarksTo(part: Int) = markReader.withLock {
        try {
            for (next in 1..part) {
                if (next in marks) continue
                val before = core.call<Reading>(name, *parameters, "limit" to size, *placeOf(next - 1))
                remember(next, before)
                if (next !in marks) return@withLock
            }
        } catch (failure: ClientFailure) {
            problems[part] = Problem(failure.message, failure.code, failure.status)
        }
    }
}
