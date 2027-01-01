package app.baander.core

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.client.ClientFailure
import kotlinx.coroutines.Job

/**
 * Something that a member chooses and the server keeps, such as the speed of a show. What they have chosen counts at once, until
 * what is [shown] has been read again or the server has refused it. [valueIn] finds it there, and [change] tells it to the server.
 */
@Stable
class Choice<Value>(private val news: News, private val shown: Shown, private val valueIn: (Reading) -> Value, private val change: suspend (Value) -> Unit) {
    /** What the member has just chosen. Once the server has it, [before] is the reading that does not say so yet. */
    private class Chosen<Value>(val value: Value, val before: Reading? = null)

    private var latest by mutableStateOf<Chosen<Value>?>(null)

    val value: Value
        get() {
            val chosen = latest
            val counts = chosen != null && (chosen.before == null || chosen.before === shown.reading)
            return if (counts) chosen.value else valueIn(shown.reading)
        }

    fun choose(value: Value): Job {
        val chosen = Chosen(value)
        latest = chosen
        return news.work {
            try {
                change(value)
                if (latest === chosen) latest = Chosen(value, shown.reading).takeIf { valueIn(shown.reading) != value }
            } catch (failure: ClientFailure) {
                if (latest === chosen) latest = null
                throw failure
            }
        }
    }
}
