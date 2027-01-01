package app.baander.core

import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Stable
import androidx.compose.runtime.snapshotFlow
import kotlinx.coroutines.flow.onEach

/** A list of the server that the core reads in parts, each after the ones before. A row stands for [itemsIn] it, which is one unless it is a heading. */
@Stable
open class GrowingList(private val watched: Watched<Reading>, private val itemsIn: (Item) -> Int = { 1 }) {
    /**
     * The core begins with the first part for somebody who comes back. What they saw before stays until as many are there
     * again.
     */
    val shown: Shown = Shown(
        Watched(watched.onEach { if (isShort(it) && !it.loadingMore) watched.more() }, watched.retry, watched.refresh, watched.more),
        isWhole = { !it.loading && !isShort(it) },
    )

    /**
     * The rows, how many items are there, and how many follow them on the server, which is one where only that is known. The content
     * of a lazy list has to read all three itself: beside one that is older than the others it would have too few rows for a moment,
     * and lose its place.
     */
    val rows get() = shown.rows
    val count get() = countOf(shown.reading)
    val awaited get() = if (shown.reading.complete) 0 else (shown.reading.total - count).coerceAtLeast(1)
    val isLoading get() = shown.reading.loading

    /** Why there is nothing, and why there are no items or not the next ones. */
    val failure get() = shown.reading.failure
    val problem get() = shown.failure ?: shown.reading.moreFailure

    fun retry() = if (shown.failure != null) shown.retry() else watched.more()

    /** Reads the next part each time that its beginning is near the row that is [lastSeen]. */
    suspend fun follow(lastSeen: () -> Int): Unit =
        snapshotFlow { (lastSeen() + AHEAD >= count) to shown.reading }.collect { (isNearEnd) -> if (isNearEnd) more() }

    private fun more() {
        if (shown.reading.run { isAnswered && !complete && !loadingMore && moreFailure == null }) watched.more()
    }

    private fun isShort(reading: Reading) = reading.run { isAnswered && !complete && moreFailure == null } && countOf(reading) < count

    private fun countOf(reading: Reading) = reading.rows.sumOf(itemsIn)

    private companion object {
        /** So many rows before the end of what is there the next part is asked for. */
        const val AHEAD = 24
    }
}

/**
 * A list whose rows the core puts under headings, such as the issues of a magazine under their years. A row is a heading with its
 * [members]. The core reads [size] of them at a time.
 */
@Stable
class GroupedList(core: ClientCore, name: String, vararg parameters: Pair<String, Any?>, private val members: String, size: Int = 100) :
    GrowingList(core.watch(name, *parameters, "limit" to size), { it.items(members).size }) {
    val groups get() = rows
    fun membersOf(group: Item) = group.items(members)
}

/** Keeps a [list] and its next parts current while the page can be seen that shows it in [state]. */
@Composable
fun FollowingParts(list: GrowingList, state: LazyGridState) {
    Following(list.shown)
    WhileSeen(list) { list.follow { state.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: 0 } }
}

/** Until the page shows any row, the parts are read up to the place that Android has kept of it. */
@Composable
fun FollowingParts(list: GrowingList, state: LazyListState) {
    Following(list.shown)
    WhileSeen(list) { list.follow { state.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: state.firstVisibleItemIndex } }
}
