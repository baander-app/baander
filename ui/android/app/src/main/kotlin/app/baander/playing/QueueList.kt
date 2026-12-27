package app.baander.playing

import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.res.stringResource
import app.baander.R
import app.baander.core.Item
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.DragHandle
import app.baander.design.IconButton
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.MenuItem
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.clock
import app.baander.design.rememberReordering
import app.baander.design.reorderable
import app.baander.library.Cover
import app.baander.library.Ways
import app.baander.library.rowPadding
import app.baander.library.songMenu
import kotlin.time.Duration.Companion.seconds

/** The songs that play and follow, and [where] they are from. "Edit" gives each a button that removes it and a handle that moves it. */
@Composable
internal fun QueueList(playing: Playing, ways: Ways, where: String) {
    var isEditing by rememberSaveable { mutableStateOf(false) }
    val tracks = playing.queue.tracks
    // Among which songs, from where and to where a person is dragging one now. The core hears of it when they let go.
    var moved by remember { mutableStateOf<Triple<List<Item>, Int, Int>?>(null) }
    // Another device can put its own queue here at any moment, and the places of the song are none in that one.
    fun held() = moved?.takeIf { it.first == playing.queue.tracks }
    val queue = held()?.let { (_, from, to) -> playing.queue.moved(from, to) } ?: playing.queue
    val state = rememberLazyListState(initialFirstVisibleItemIndex = queue.index)
    val reordering = rememberReordering(
        state,
        first = 1,
        queue.tracks.size,
        onShift = { from, to -> moved = Triple(tracks, moved?.second ?: from, to).takeIf { it.second != it.third } },
        onDrop = {
            held()?.let { (_, from, to) -> playing.move(from, to) }
            moved = null
        },
    )
    LaunchedEffect(tracks) { reordering.end() }
    val keys = keysOf(queue.tracks)
    LazyColumn(Modifier.fillMaxSize(), state, rowPadding) {
        item("head") {
            Row(Modifier.fillMaxWidth(), verticalAlignment = Alignment.CenterVertically) {
                Text(where, TextRole.BodySm, Modifier.weight(1f).padding(start = Space.Sm), BaanderTheme.colors.mutedForeground, cut = true)
                Button(stringResource(if (isEditing) R.string.done else R.string.edit), { isEditing = !isEditing }, kind = ButtonKind.Link)
            }
        }
        itemsIndexed(queue.tracks, { index, _ -> keys[index] }) { index, song ->
            ListRow(
                song.title,
                { playing.playAt(index) },
                if (isEditing) reorderable(reordering, index) else Modifier,
                subtitle = song.text("artistName"),
                time = if (isEditing) null else lengthOf(song),
                isPlaying = index == queue.index,
                menu = if (isEditing) null else ({ songMenu(ways, song) + MenuItem(stringResource(R.string.queue_remove), isDestructive = true) { playing.remove(index) } }),
                end = {
                    if (isEditing) {
                        IconButton(Lucide.X, stringResource(R.string.remove_named, song.title), { playing.remove(index) })
                        DragHandle(reordering, index, stringResource(R.string.move_named, song.title))
                    }
                },
            ) { Cover(song.artworkUrl, song.title) }
        }
    }
}

/** Null where the core does not know it. */
internal fun lengthOf(song: Item): String? = song.number("length").takeIf { it > 0 }?.let { clock(it.seconds) }

/** A song can stand in the queue several times. */
@Composable
private fun keysOf(songs: List<Item>): List<String> = remember(songs) {
    val seen = mutableMapOf<String, Int>()
    songs.map { song -> "${song.id} ${seen.merge(song.id, 1, Int::plus)}" }
}
