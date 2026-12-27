package app.baander.core

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.client.ClientFailure
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch

/** What became of something that a person has done, told once on whatever page they are by then. */
@Stable
class News(private val scope: CoroutineScope) {
    /** [undo] takes back what the text is about. */
    class Message(val text: String, val isError: Boolean, val undo: (() -> Unit)?)

    var current by mutableStateOf<Message?>(null)
        private set

    fun tell(text: String, isError: Boolean = false, undo: (() -> Unit)? = null) {
        if (text.isNotEmpty()) current = Message(text, isError, undo)
    }

    /** The person has read it. */
    fun dismiss(message: Message) {
        if (current === message) current = null
    }

    /** Does what a person asked for, and tells why when it fails. A play that another one has overtaken tells nothing. */
    fun work(task: suspend () -> Unit): Job = scope.launch {
        try {
            task()
        } catch (failure: ClientFailure) {
            if (failure.code != "overtaken") tell(failure.message, isError = true)
        }
    }
}
