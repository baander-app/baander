package app.baander.reading

import androidx.compose.foundation.layout.Arrangement
import androidx.compose.foundation.layout.Column
import androidx.compose.foundation.layout.Row
import androidx.compose.foundation.layout.fillMaxWidth
import androidx.compose.foundation.layout.padding
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.input.rememberTextFieldState
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.key
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberCoroutineScope
import androidx.compose.runtime.setValue
import androidx.compose.ui.Modifier
import androidx.compose.ui.focus.FocusRequester
import androidx.compose.ui.focus.focusRequester
import androidx.compose.ui.res.stringResource
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.unit.dp
import app.baander.R
import app.baander.client.ClientFailure
import app.baander.core.Item
import app.baander.core.News
import app.baander.design.Button
import app.baander.design.ButtonKind
import app.baander.design.Field
import app.baander.design.Sheet
import app.baander.design.TextRole
import kotlinx.coroutines.launch

/** The note that a member is writing about a bookmark or a highlight, in an issue or in a book. */
@Stable
class Notes(private val news: News) {
    /** It begins with the [note] that is there, and belongs to a [page] of an issue or to a [place] in a book. */
    class Writing(val page: Int, val place: String, val note: String, internal val save: suspend (String) -> Item)

    var writing by mutableStateOf<Writing?>(null)
        private set

    fun writeOnPage(page: Int, note: String, save: suspend (String) -> Item) {
        writing = Writing(page, "", note, save)
    }

    fun writeAt(place: String, note: String, save: suspend (String) -> Item) {
        writing = Writing(0, place, note, save)
    }

    fun stop() {
        writing = null
    }

    /** Throws a ClientFailure when the server does not take the note. */
    suspend fun save(written: Writing, note: String) {
        val answer = written.save(note)
        if (writing === written) writing = null
        news.tell(answer.text("message"))
    }
}

/** The note that the member is writing. What they have typed stays until the server has it. */
@Composable
fun NoteSheet(notes: Notes) {
    val writing = notes.writing ?: return
    key(writing) {
        val note = rememberTextFieldState(writing.note)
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
        Sheet(if (writing.page > 0) stringResource(R.string.note_page, writing.page) else writing.place, notes::stop) {
            Column(Modifier.padding(horizontal = 12.dp)) {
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
                Row(Modifier.fillMaxWidth().padding(top = 16.dp), Arrangement.spacedBy(8.dp)) {
                    Button(stringResource(R.string.cancel), notes::stop, Modifier.weight(1f), role = TextRole.Body)
                    Button(stringResource(R.string.note_save), save, Modifier.weight(1f), ButtonKind.Primary, enabled = !isSending, role = TextRole.Body)
                }
            }
            LaunchedEffect(Unit) { focus.requestFocus() }
        }
    }
}
