package app.baander.library

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListState
import androidx.compose.foundation.lazy.itemsIndexed
import androidx.compose.foundation.lazy.rememberLazyListState
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Following
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.call
import app.baander.core.perform
import app.baander.core.shown
import app.baander.design.BackBar
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.DragHandle
import app.baander.design.Field
import app.baander.design.IconButton
import app.baander.design.ListRow
import app.baander.design.Lucide
import app.baander.design.SettingRow
import app.baander.design.Sheet
import app.baander.design.Skeleton
import app.baander.design.Space
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.design.BaanderTheme
import app.baander.design.rememberReordering
import app.baander.design.reorderable
import kotlinx.coroutines.launch

@Stable
class PlaylistModel(private val core: ClientCore, private val news: News, id: String, viewer: String) {
    val playlist = core.shown("library.playlist", "publicId" to id, "viewer" to viewer)

    /** The songs as a person has just put them, until the server's next answer, and the answer that they moved in. */
    private var arranged by mutableStateOf<Pair<Item?, List<Item>>?>(null)

    val songs: List<Item> get() = arranged?.takeIf { it.first == playlist.value }?.second ?: playlist.value?.items("songs").orEmpty()

    fun shift(from: Int, to: Int) {
        arranged = playlist.value to songs.toMutableList().apply { add(to, removeAt(from)) }
    }

    fun saveOrder() = news.work {
        val value = playlist.value ?: return@work
        try {
            core.perform("playlists.reorder", "publicId" to value.id, "songIds" to songs.map(Item::id), "expectedRevision" to value.text("revision"))
        } catch (failure: ClientFailure) {
            arranged = null
            throw failure
        }
    }
}

@Composable
fun PlaylistPage(model: PlaylistModel, ways: Ways, onBack: () -> Unit) {
    Following(model.playlist)
    val playlist = model.playlist.value
    val state = rememberLazyListState()
    var isEditing by rememberSaveable { mutableStateOf(false) }
    val mayEdit = playlist?.isTrue("mayEditSongs") == true && model.songs.isNotEmpty()
    Column(Modifier.fillMaxSize()) {
        BackBar(null, onBack) {
            if (mayEdit) Button(stringResource(if (isEditing) R.string.done else R.string.edit), { isEditing = !isEditing }, kind = ButtonKind.Link)
        }
        Readable(playlist != null, model.playlist.reading.failure, model.playlist::retry) {
            if (playlist != null) PlaylistSongs(model, playlist, ways, state, isEditing && mayEdit)
        }
    }
}

@Composable
private fun PlaylistSongs(model: PlaylistModel, playlist: Item, ways: Ways, state: LazyListState, isEditing: Boolean) {
    val songs = model.songs
    val choice = Choice(songs, playlist.id, playlist.title)
    val reordering = rememberReordering(state, first = 1, songs.size, model::shift, onDrop = { model.saveOrder() })
    LazyColumn(Modifier.fillMaxSize(), state, rowPadding) {
        item("head") {
            Column(Modifier.padding(horizontal = Space.Sm)) {
                Text(playlist.title, TextRole.TitleLg, Modifier.padding(top = 8.dp, bottom = 4.dp), heading = true)
                Text(playlist.text("detailText"), TextRole.BodySm, color = BaanderTheme.colors.mutedForeground)
            }
            if (playlist.isTrue("playable")) PlayAndShuffle(ways, choice)
            if (songs.isEmpty()) Nothing(stringResource(if (playlist.isTrue("mayEditSongs")) R.string.playlist_empty_own else R.string.playlist_empty))
        }
        itemsIndexed(songs, { _, song -> song.id }) { index, song ->
            if (isEditing) {
                ListRow(
                    song.title,
                    { ways.music.play(choice, index) },
                    reorderable(reordering, index),
                    subtitle = song.text("artistName"),
                    isPlaying = ways.personal.nowPlaying.isSong(song.id),
                    end = {
                        IconButton(Lucide.X, stringResource(R.string.remove_named, song.title), { ways.music.removeFromPlaylist(playlist, song) })
                        DragHandle(reordering, index, stringResource(R.string.move_named, song.title))
                    },
                )
            } else {
                Box(Modifier.padding(bottom = 2.dp)) {
                    SongRow(song, ways, playlist.takeIf { it.isTrue("mayEditSongs") }) { ways.music.play(choice, index) }
                }
            }
        }
    }
}

/** What a person has chosen to put into a playlist, while they choose which one. */
@Stable
class PlaylistPicker(private val core: ClientCore, private val music: MusicActions, private val viewer: String) {
    class Chosen(val kind: String, val item: Item)

    var chosen by mutableStateOf<Chosen?>(null)
        private set
    val playlists by lazy { core.shown("library.playlists", "viewer" to viewer, "all" to true) }

    fun open(kind: String, item: Item) {
        chosen = Chosen(kind, item)
    }

    fun close() {
        chosen = null
    }

    fun addTo(playlist: Item, chosen: Chosen) = music.addToPlaylist(playlist.id, chosen.kind, chosen.item)

    /** The new playlist, with a sentence about songs that could not be added. */
    suspend fun create(name: String, chosen: Chosen?): Item =
        core.call("playlists.create", "name" to name, "songIds" to chosen?.let { music.songIdsOf(it.kind, it.item) }.orEmpty())
}

/** The playlists that take songs, and a way to a new one. */
@Composable
fun PlaylistSheet(picker: PlaylistPicker, news: News) {
    val chosen = picker.chosen ?: return
    var isNaming by remember(chosen) { mutableStateOf(false) }
    if (isNaming) {
        return NewPlaylist(picker, news, chosen) { picker.close() }
    }
    Following(picker.playlists)
    val reading = picker.playlists.reading
    Sheet(stringResource(R.string.add_to_playlist), picker::close) {
        SettingRow(stringResource(R.string.playlist_new), { isNaming = true }, icon = Lucide.Plus, opens = false)
        if (reading.loading) Skeleton(Modifier.padding(8.dp))
        reading.failure?.let { Text(it.message, TextRole.BodySm, Modifier.padding(12.dp, 8.dp), BaanderTheme.colors.destructive) }
        for (playlist in reading.rows.filter { it.isTrue("takesSongs") }) {
            ListRow(playlist.title, {
                picker.addTo(playlist, chosen)
                picker.close()
            }, subtitle = playlist.text("songsText")) { Mosaic(playlist.texts("artworkUrls"), playlist.title) }
        }
    }
}

/** Asks for the name of a new playlist, which begins with the songs of [chosen]. [onDone] gets its id, or null. */
@Composable
fun NewPlaylist(picker: PlaylistPicker, news: News, chosen: PlaylistPicker.Chosen? = null, onDone: (String?) -> Unit) {
    val name = rememberTextFieldState()
    val scope = rememberCoroutineScope()
    val focus = remember { FocusRequester() }
    var problem by remember { mutableStateOf<String?>(null) }
    var isSending by remember { mutableStateOf(false) }
    val create = {
        if (!isSending) {
            isSending = true
            scope.launch {
                try {
                    val created = picker.create(name.text.toString(), chosen)
                    val notice = created.text("notice")
                    news.tell(notice.ifEmpty { created.text("message") }, isError = notice.isNotEmpty())
                    onDone(created.item("playlist")?.id)
                } catch (failure: ClientFailure) {
                    problem = failure.message
                }
                isSending = false
            }
        }
    }
    Sheet(stringResource(R.string.playlist_new), { onDone(null) }) {
        Column(Modifier.padding(horizontal = 12.dp)) {
            Field(
                name,
                stringResource(R.string.playlist_name),
                Modifier.focusRequester(focus),
                error = problem,
                keyboardOptions = KeyboardOptions(KeyboardCapitalization.Sentences, imeAction = ImeAction.Done),
                onSubmit = { create() },
            )
            Row(Modifier.fillMaxWidth().padding(top = 16.dp), Arrangement.spacedBy(8.dp)) {
                Button(stringResource(R.string.not_now), { onDone(null) }, Modifier.weight(1f), role = TextRole.Body)
                Button(stringResource(R.string.playlist_create), { create() }, Modifier.weight(1f), ButtonKind.Primary, role = TextRole.Body)
            }
        }
        LaunchedEffect(Unit) { focus.requestFocus() }
    }
}
