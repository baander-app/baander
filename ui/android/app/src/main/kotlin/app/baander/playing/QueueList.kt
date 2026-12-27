package app.baander.playing

import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.runtime.Composable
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
    // From where to where a person is dragging a song now. The core hears of it when they let go.
    var moved by remember { mutableStateOf<Pair<Int, Int>?>(null) }
    val queue = moved?.let { (from, to) -> playing.queue.moved(from, to) } ?: playing.queue
    val state = rememberLazyListState(initialFirstVisibleItemIndex = queue.index)
    val reordering = rememberReordering(
        state,
        first = 1,
        queue.tracks.size,
        onShift = { from, to -> moved = ((moved?.first ?: from) to to).takeIf { it.first != it.second } },
        onDrop = {
            moved?.let { (from, to) -> playing.move(from, to) }
            moved = null
        },
    )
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
                time = clock(song.number("length").seconds).takeIf { !isEditing && song.number("length") > 0 },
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

/** A song can stand in the queue several times. */
@Composable
private fun keysOf(songs: List<Item>): List<String> = remember(songs) {
    val seen = mutableMapOf<String, Int>()
    songs.map { song -> "${song.id} ${seen.merge(song.id, 1, Int::plus)}" }
}
