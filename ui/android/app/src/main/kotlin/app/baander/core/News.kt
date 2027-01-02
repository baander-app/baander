package app.baander.core

import androidx.annotation.StringRes
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.R
import app.baander.client.ClientFailure
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Job
import kotlinx.coroutines.launch

/** What became of something that a person has done, told once on whatever page they are by then. */
@Stable
class News(private val scope: CoroutineScope) {
    /** [onAction] is what a person can do about it, by a button with the text [action]. */
    class Message(val text: String, val isError: Boolean, @param:StringRes val action: Int, val onAction: (() -> Unit)?)

    var current by mutableStateOf<Message?>(null)
        private set

    fun tell(text: String, isError: Boolean = false, @StringRes action: Int = R.string.undo, onAction: (() -> Unit)? = null) {
        if (text.isNotEmpty()) current = Message(text, isError, action, onAction)
    }

    /** The person has read it. */
    fun dismiss(message: Message) {
        if (current === message) current = null
    }

    /** What was told last has been overtaken by something that shows by itself. */
    fun clear() {
        current = null
    }

    /** Does what a person asked for, and tells why when it fails. A play that another one or the next member has overtaken tells nothing. */
    fun work(task: suspend () -> Unit): Job = scope.launch {
        try {
            task()
        } catch (failure: ClientFailure) {
            if (failure.code != "overtaken" && failure.code != MEMBER_CHANGED) tell(failure.message, isError = true)
        }
    }
}
