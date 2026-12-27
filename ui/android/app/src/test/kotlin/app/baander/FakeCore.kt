package app.baander

import app.baander.client.ClientFailure
import app.baander.core.ClientCore
import app.baander.core.Watched
import app.baander.core.json
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.flow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.onStart
import kotlinx.serialization.DeserializationStrategy
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject

/** A client core that shows what a test puts into its states, and answers what the test wants. */
class FakeCore : ClientCore {
    private val states = mutableMapOf<String, MutableStateFlow<JsonElement>>()
    private val answers = mutableMapOf<String, (JsonObject) -> JsonElement>()

    /** The calls and what was read again, as `server.set {"address":"https://music.baander.app"}`. */
    val calls = mutableListOf<String>()

    /** The states that somebody has begun to follow, one entry for each time. */
    val followed = mutableListOf<String>()

    /** The newest call with this name, without the name. */
    fun last(name: String): String? = calls.lastOrNull { it.startsWith("$name ") }?.substringAfter(' ')

    fun show(name: String, value: String) {
        val element = json.parseToJsonElement(value)
        states.getOrPut(name) { MutableStateFlow(element) }.value = element
    }

    fun answer(name: String, answer: (JsonObject) -> String) {
        answers[name] = { json.parseToJsonElement(answer(it)) }
    }

    fun refuse(name: String, message: String, code: String = "", status: Int? = null) {
        answers[name] = { throw ClientFailure(message, code, status) }
    }

    override suspend fun <Value> call(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Value {
        val state = states[name]
        if (state != null) return json.decodeFromJsonElement(value, state.value)
        calls += "$name $parameters"
        return json.decodeFromJsonElement(value, answers[name]?.invoke(parameters) ?: JsonNull)
    }

    override suspend fun give(name: String, parameters: JsonObject, bytes: ByteArray) {
        calls += "$name $parameters"
    }

    override fun <Value> watch(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Watched<Value> {
        val values = states[name]?.map { json.decodeFromJsonElement(value, it) }
            ?: flow { throw ClientFailure("The client core has no state $name.", "unknown_name") }
        return Watched(values.onStart { followed += name }, retry = { calls += "$name retry" }, refresh = { calls += "$name refresh" })
    }
}
