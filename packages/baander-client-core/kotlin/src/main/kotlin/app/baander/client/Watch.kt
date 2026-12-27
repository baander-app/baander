package app.baander.client

import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.FlowCollector
import kotlinx.coroutines.withContext
import kotlinx.serialization.DeserializationStrategy

/**
 * The values of a state: the present one, then every change, until a [ClientFailure] ends it. Each collection is a
 * watch of its own, which the core ends with the collection.
 *
 * A slow collector gets every value. For a state that a screen shows, `conflate()` leaves out all but the newest;
 * the names that report changes need each one.
 *
 * The functions tell the core about the screen, from any thread.
 */
class Watch<Value> internal constructor(
    private val core: Core, private val name: String, private val parameters: ByteArray, private val value: DeserializationStrategy<Value>,
) : Flow<Value> {
    // On the client's thread
    private val running = mutableSetOf<Long>()
    private var isHidden = false
    private var isHeld = false

    /** The screen is shown again, as at the beginning. */
    fun show() = core.on { isHidden = false; tell(SHOW) }

    /** The screen is hidden, and what it watches is not read again before it is shown. */
    fun hide() = core.on { isHidden = true; tell(HIDE) }

    /** A person edits or the screen writes, so nothing changes under it. */
    fun hold() = core.on { isHeld = true; tell(HOLD) }
    fun release() = core.on { isHeld = false; tell(RELEASE) }
    fun refresh() = core.on { tell(REFRESH) }

    /** Reads the next part of a list too. */
    fun more() = core.on { tell(MORE) }

    /** Reads again after a failure and says so. */
    fun retry() = core.on { tell(RETRY) }

    override suspend fun collect(collector: FlowCollector<Value>) {
        val values = Channel<ByteArray>(Channel.UNLIMITED)
        // On the client's thread
        var id = 0L
        var hasEnded = false
        core.on(hasEnded = { values.close(ClientFailure.ended()) }) {
            if (hasEnded) return@on
            id = core.watch(name, parameters) { result -> result.onSuccess { values.trySend(it.json) }.onFailure { values.close(it) } }
            running += id
            if (isHidden) core.tell(id, HIDE)
            if (isHeld) core.tell(id, HOLD)
        }
        try {
            for (json in values) collector.emit(withContext(Dispatchers.Default) { decoded(json, value) })
        } finally {
            core.on {
                hasEnded = true
                running -= id
                core.cancel(id)
            }
        }
    }

    private fun tell(command: Int) = running.forEach { core.tell(it, command) }

    private companion object {
        const val SHOW = 0
        const val HIDE = 1
        const val HOLD = 2
        const val RELEASE = 3
        const val REFRESH = 4
        const val MORE = 5
        const val RETRY = 6
    }
}
