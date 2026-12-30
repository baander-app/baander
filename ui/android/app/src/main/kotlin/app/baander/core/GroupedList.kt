package app.baander.core

import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.grid.LazyGridState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.Stable
import androidx.compose.runtime.snapshotFlow
import kotlinx.coroutines.flow.onEach

/**
 * A list of the server whose rows the core puts under headings, such as the issues of a magazine under their years. A row
 * is a heading with its [members]. The core reads [size] of them at a time.
 */
@Stable
class GroupedList(core: ClientCore, name: String, vararg parameters: Pair<String, Any?>, private val members: String, size: Int = 100) {
    private val watched = core.watch<Reading>(name, *parameters, "limit" to size)

    /**
     * The core begins with the first part for somebody who comes back. What they saw before stays until as many are there
     * again.
     */
    val shown: Shown = Shown(
        Watched(watched.onEach { if (isShort(it) && !it.loadingMore) watched.more() }, watched.retry, watched.refresh, watched.more),
        isWhole = { !it.loading && !isShort(it) },
    )

    /**
     * The headings, how many members are there, and how many follow them on the server. The content of a lazy list has to read
     * all three itself: beside one that is older than the others it would have too few rows for a moment, and lose its place.
     */
    val groups get() = shown.rows
    val count get() = countOf(shown.reading)
    val awaited get() = if (shown.reading.complete) 0 else (shown.reading.total - count).coerceAtLeast(0)
    val isLoading get() = shown.reading.loading

    /** Why there is nothing, and why there are no members or not the next ones. */
    val failure get() = shown.reading.failure
    val problem get() = shown.failure ?: shown.reading.moreFailure

    fun membersOf(group: Item) = group.items(members)

    fun retry() = if (shown.failure != null) shown.retry() else watched.more()

    /** Reads the next part each time that its beginning is near the row that is [lastSeen]. */
    suspend fun follow(lastSeen: () -> Int): Unit =
        snapshotFlow { (lastSeen() + AHEAD >= count) to shown.reading }.collect { (isNearEnd) -> if (isNearEnd) more() }

    private fun more() {
        if (shown.reading.run { isAnswered && !complete && !loadingMore && moreFailure == null }) watched.more()
    }

    private fun isShort(reading: Reading) = reading.run { isAnswered && !complete && moreFailure == null } && countOf(reading) < count

    private fun countOf(reading: Reading) = reading.rows.sumOf { it.items(members).size }

    private companion object {
        /** So many rows before the end of what is there the next part is asked for. */
        const val AHEAD = 24
    }
}

/** Keeps a [list] and its next parts current while the page can be seen that shows it in [state]. */
@Composable
fun FollowingGroups(list: GroupedList, state: LazyGridState) {
    Following(list.shown)
    WhileSeen(list) { list.follow { state.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: 0 } }
}

@Composable
fun FollowingGroups(list: GroupedList, state: LazyListState) {
    Following(list.shown)
    WhileSeen(list) { list.follow { state.layoutInfo.visibleItemsInfo.lastOrNull()?.index ?: 0 } }
}
