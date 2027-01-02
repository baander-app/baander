package app.baander.reading

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.RowScope
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.foundation.text.input.setTextAndPlaceCursorAtEnd
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawBehind
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.layout.Layout
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.Item
import app.baander.core.News
import app.baander.design.BaanderTheme
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Field
import app.baander.design.Sheet
import app.baander.design.Text
import app.baander.design.TextRole
import app.baander.start.outdented
import kotlinx.coroutines.launch

/**
 * The note that a member is writing about a bookmark or a highlight, in an issue or in a book. What they have typed and not saved
 * is there when they come back to the same mark, until the app ends or they discard it.
 */
@Stable
class Notes(private val news: News) {
    /**
     * It begins with the [note] that is there, and belongs to a [page] of an issue or to a [place] in a book. That of a highlight
     * is about a [passage], and that of a bookmark can go with [it][remove]. [mark] tells it from every other one.
     */
    class Writing(
        val mark: String, val page: Int, val place: String, val note: String, val passage: String, internal val remove: (() -> Unit)?, internal val save: suspend (String) -> Item,
    )

    /** What was typed and not sent, by the mark. */
    private val drafts = mutableMapOf<String, String>()

    var writing by mutableStateOf<Writing?>(null)
        private set

    fun writeOnPage(mark: String, page: Int, note: String, passage: String = "", remove: (() -> Unit)? = null, save: suspend (String) -> Item) {
        writing = Writing(mark, page, "", note, passage, remove, save)
    }

    fun writeAt(mark: String, place: String, note: String, passage: String = "", remove: (() -> Unit)? = null, save: suspend (String) -> Item) {
        writing = Writing(mark, 0, place, note, passage, remove, save)
    }

    /** What was typed before and not saved. */
    fun draftOf(writing: Writing) = drafts[writing.mark]

    /** Takes the bookmark away with its note. */
    fun remove(written: Writing) {
        drafts.remove(written.mark)
        writing = null
        written.remove?.invoke()
    }

    /** The server keeps what it has, and what is [typed] stays here. */
    fun leave(typed: String) {
        writing?.let { if (typed == it.note) drafts.remove(it.mark) else drafts[it.mark] = typed }
        writing = null
    }

    /** Throws a ClientFailure when the server does not take the note. */
    suspend fun save(written: Writing, note: String) {
        val answer = written.save(note)
        drafts.remove(written.mark)
        if (writing === written) writing = null
        news.tell(answer.text("message"))
    }
}

/** The note that the member is writing. What they have typed stays until the server has it. [Over pages][overPages] it darkens none. */
@Composable
fun NoteSheet(notes: Notes, overPages: Boolean) {
    val writing = notes.writing ?: return
    key(writing) {
        var hasDraft by remember { mutableStateOf(notes.draftOf(writing) != null) }
        val note = rememberTextFieldState(notes.draftOf(writing) ?: writing.note)
        val scope = rememberCoroutineScope()
        val focus = remember { FocusRequester() }
        var problem by remember { mutableStateOf<String?>(null) }
        var isSending by remember { mutableStateOf(false) }
        val save = {
            isSending = true
            scope.launch {
                try {
                    notes.save(writing, note.text.toString())
                } catch (failure: ClientFailure) {
                    problem = failure.message
                }
                isSending = false
            }
            Unit
        }
        val leave = { notes.leave(note.text.toString()) }
        Sheet(if (writing.page > 0) stringResource(R.string.note_page, writing.page) else writing.place, leave, showsPage = overPages) {
            Column(Modifier.padding(horizontal = 12.dp)) {
                if (writing.passage.isNotEmpty()) Passage(writing.passage)
                Field(
                    note,
                    stringResource(R.string.note),
                    Modifier.focusRequester(focus),
                    showLabel = false,
                    placeholder = stringResource(R.string.note),
                    error = problem,
                    keyboardOptions = KeyboardOptions(KeyboardCapitalization.Sentences),
                    lines = 4,
                )
                if (hasDraft) NotSavedYet {
                    note.setTextAndPlaceCursorAtEnd(writing.note)
                    hasDraft = false
                    focus.requestFocus()
                }
                Answers(canRemove = writing.remove != null, { notes.remove(writing) }) {
                    Button(stringResource(R.string.cancel), leave, Modifier.weight(1f), role = TextRole.Body)
                    Button(stringResource(R.string.note_save), save, Modifier.weight(1f), ButtonKind.Primary, enabled = !isSending, role = TextRole.Body)
                }
            }
            LaunchedEffect(Unit) { focus.requestFocus() }
        }
    }
}

/** What takes the bookmark away stands above the other buttons, and behind them for the Tab key, which leads from the field to them. */
@Composable
private fun Answers(canRemove: Boolean, onRemove: () -> Unit, others: @Composable RowScope.() -> Unit) = Layout(
    {
        Row(Modifier.fillMaxWidth().padding(top = if (canRemove) 0.dp else 16.dp), Arrangement.spacedBy(8.dp), content = others)
        if (canRemove) Button(stringResource(R.string.bookmark_remove), onRemove, Modifier.outdented(20.dp).padding(top = 8.dp), ButtonKind.Link)
    },
) { parts, room ->
    val drawn = parts.map { it.measure(room.copy(minHeight = 0)) }
    val above = drawn.getOrNull(1)?.height ?: 0
    layout(room.maxWidth, drawn.sumOf { it.height }) {
        drawn[0].placeRelative(0, above)
        drawn.getOrNull(1)?.placeRelative(0, 0)
    }
}

/** The field has words from before, which the server does not have. */
@Composable
private fun NotSavedYet(onDiscard: () -> Unit) {
    val sentence = @Composable { modifier: Modifier -> Text(stringResource(R.string.note_unsaved), TextRole.BodySm, modifier, BaanderTheme.colors.mutedForeground) }
    val discard = @Composable { modifier: Modifier -> Button(stringResource(R.string.note_discard), onDiscard, modifier, ButtonKind.Link) }
    if (BaanderTheme.hasLargeText) Column(Modifier.padding(top = 8.dp)) {
        sentence(Modifier)
        discard(Modifier.outdented(20.dp))
    } else Row(Modifier.padding(top = 4.dp), verticalAlignment = Alignment.CenterVertically) {
        sentence(Modifier.weight(1f, fill = false))
        discard(Modifier)
    }
}

/** What a note is about, which the sheet can cover. */
@Composable
private fun Passage(words: String) {
    val line = BaanderTheme.colors.border
    Text(
        words,
        TextRole.Body,
        Modifier.padding(bottom = 12.dp).drawBehind { drawRect(line, size = Size(3.dp.toPx(), size.height)) }.padding(start = 12.dp),
        BaanderTheme.colors.mutedForeground,
        cut = true,
        lines = 4,
    )
}
