package app.baander.core

import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.Lifecycle
import androidx.lifecycle.compose.LocalLifecycleOwner
import androidx.lifecycle.repeatOnLifecycle
import app.baander.client.ClientFailure
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.catch
import kotlinx.serialization.Serializable

/** What the core has of a list or of one thing on the server. The value of a list says what the answer has besides its rows. */
@Serializable
data class Reading(
    val rows: List<Item> = emptyList(),
    val value: Item? = null,
    val total: Int = 0,
    val loading: Boolean = false,
    val failure: Problem? = null,
    /** Nothing follows these rows. */
    val complete: Boolean = true,
    val loadingMore: Boolean = false,
    /** Why the next part of the list did not come. */
    val moreFailure: Problem? = null,
) {
    val isAnswered get() = !loading && failure == null
}

/**
 * A reading that a page shows. It stays when the page is left, so that somebody who comes back finds it as it was, and
 * while it is read again. [isWhole] tells an answer from one that still waits for a part.
 */
@Stable
class Shown(private val watched: Watched<Reading>, val isWhole: (Reading) -> Boolean = { !it.loading }) {
    var reading by mutableStateOf(Reading(loading = true))
        private set

    /** Why the [reading], which is there, could not be read again. */
    var problem by mutableStateOf<Problem?>(null)
        private set

    val rows get() = reading.rows
    val value get() = reading.value
    val failure get() = reading.failure ?: problem

    fun retry() = watched.retry()

    /** Follows the state for as long as the caller runs. */
    suspend fun follow() = watched.failing { Reading(failure = it) }.collect { next ->
        val isKept = reading.failure == null && isWhole(reading)
        val again = next.failure?.takeUnless { it.isRefusal }
        if (!isKept || again == null && (next.failure != null || isWhole(next))) reading = next
        problem = again.takeIf { isKept }
    }
}

fun ClientCore.shown(name: String, vararg parameters: Pair<String, Any?>) = Shown(watch(name, *parameters))

/** On a TV the turn of the member who has asked is over. Their pages are about to go. */
const val MEMBER_CHANGED = "member_changed"

/** A watch that the core ends, with its reason as the last value. The end of a member's turn is none that somebody reads. */
internal fun <Value> Flow<Value>.failing(value: (Problem) -> Value): Flow<Value> = catch {
    if (it !is ClientFailure) throw it
    if (it.code != MEMBER_CHANGED) emit(value(Problem(it.message, it.code, it.status)))
}

/** Runs [work] while the page can be seen, and again when it is back. */
@Composable
fun WhileSeen(key: Any?, work: suspend () -> Unit) {
    val owner = LocalLifecycleOwner.current
    LaunchedEffect(key, owner) { owner.repeatOnLifecycle(Lifecycle.State.STARTED) { work() } }
}

/** Keeps the readings of a page current while it can be seen. */
@Composable
fun Following(vararg readings: Shown) {
    for (reading in readings) WhileSeen(reading, reading::follow)
}
