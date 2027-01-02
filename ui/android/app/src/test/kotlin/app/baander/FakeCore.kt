package app.baander

import app.baander.client.ClientFailure
import app.baander.client.FileReceiver
import app.baander.core.ClientCore
import app.baander.core.Watched
import app.baander.core.json
import java.nio.ByteBuffer
import kotlin.math.hypot
import kotlinx.coroutines.flow.MutableSharedFlow
import kotlinx.coroutines.flow.MutableStateFlow
import kotlinx.coroutines.flow.emitAll
import kotlinx.coroutines.flow.filter
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.flow
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.flow.merge
import kotlinx.coroutines.flow.onCompletion
import kotlinx.coroutines.flow.onStart
import kotlinx.serialization.DeserializationStrategy
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.float
import kotlinx.serialization.json.int
import kotlinx.serialization.json.jsonArray
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive

/** A client core that shows what a test puts into its states, and answers what the test wants. */
class FakeCore : ClientCore {
    private val states = mutableMapOf<String, MutableStateFlow<JsonElement>>()
    private val served = mutableMapOf<String, (JsonObject) -> JsonElement>()

    /** Counts the changes of what is served. */
    private val version = MutableStateFlow(0)
    private val ends = MutableSharedFlow<Pair<String, String>>(extraBufferCapacity = 1)
    private val answers = mutableMapOf<String, (JsonObject) -> JsonElement>()
    private val isAnswered = MutableStateFlow(true)

    /**
     * Whether the server answers. While it does not, a call waits, and whoever begins to follow a state hears no more of it
     * than what the core says first.
     */
    var isAnswering by isAnswered::value

    /** The calls and what was read again, as `server.set {"address":"https://music.baander.app"}`. */
    val calls = mutableListOf<String>()

    /** The states that somebody has begun to follow, one entry for each time. */
    val followed = mutableListOf<String>()

    /** What is being followed now, as `library.albums {"limit":100}`. */
    val following = mutableListOf<String>()

    /** The pictures of the server, and the files of books. */
    val pictures = mutableMapOf<String, ByteArray>()

    /** What the server gives under the name of an operation, such as the list of the member's podcasts. */
    val files = mutableMapOf<String, ByteArray>()

    /** What the app has given with its newest call that takes bytes. */
    var given: ByteArray? = null
        private set

    /** The pages of an open issue, in the width that the server is asked for. */
    var pageOf: (page: Int, width: Int) -> ByteArray? = { _, _ -> null }

    /** The newest call with this name, without the name. */
    fun last(name: String): String? = calls.lastOrNull { it.startsWith("$name ") }?.substringAfter(' ')

    fun show(name: String, value: String) {
        val element = json.parseToJsonElement(value)
        states.getOrPut(name) { MutableStateFlow(element) }.value = element
    }

    /** Ends whoever follows this state now. Whoever comes next follows it as before. */
    fun end(name: String, code: String) {
        ends.tryEmit(name to code)
    }

    /** A state that depends on what is asked for. It is read again after [changed]. */
    fun serve(name: String, state: (JsonObject) -> String) {
        served[name] = { json.parseToJsonElement(if (name in awaited) """{"rows":[],"loading":true}""" else state(it)) }
    }

    fun changed() {
        version.value++
    }

    /** What has not come from the server yet. */
    private val awaited = mutableSetOf<String>()

    /** From now on everything that is served is on its way, until [arrive] names it. */
    fun beSlow() {
        awaited += served.keys
        changed()
    }

    /** The answers come one after the other, each when its [name] is due. */
    fun arrive(name: String) {
        if (awaited.remove(name)) changed()
    }

    val slow: List<String> get() = awaited.toList()

    fun answer(name: String, answer: (JsonObject) -> String) {
        answers[name] = { json.parseToJsonElement(answer(it)) }
    }

    /**
     * What the core makes of a mouse: it wakes the controls near the bars, and is near to a turn in the outer eighth of a side and
     * to the corner of a page within 96 dp.
     */
    fun answerMouse() = answer("reader.pointer") {
        fun number(name: String) = it.getValue(name).jsonPrimitive.float
        val (x, y) = number("x") to number("y")
        val near = if (x < number("width") / 8) "left" else if (x > number("width") * 7 / 8) "right" else ""
        val corner = it.getValue("corners").jsonArray.map { corner -> corner.jsonObject }
            .firstOrNull { corner -> hypot(corner.getValue("x").jsonPrimitive.float - x, corner.getValue("y").jsonPrimitive.float - y) <= 96 }
        """{"wakes":${y < 96 || y > number("height") - 96},"near":"$near","corner":${corner?.get("page")}}"""
    }

    fun refuse(name: String, message: String, code: String = "", status: Int? = null) {
        answers[name] = { throw ClientFailure(message, code, status) }
    }

    override suspend fun <Value> call(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Value {
        val state = states[name]?.value ?: served[name]?.invoke(parameters)
        if (state != null) return json.decodeFromJsonElement(value, state)
        calls += "$name $parameters"
        isAnswered.first { it }
        return json.decodeFromJsonElement(value, answers[name]?.invoke(parameters) ?: JsonNull)
    }

    override suspend fun give(name: String, parameters: JsonObject, bytes: ByteArray): JsonElement {
        calls += "$name $parameters"
        given = bytes
        isAnswered.first { it }
        return answers[name]?.invoke(parameters) ?: JsonNull
    }

    override suspend fun receive(name: String, parameters: JsonObject, file: FileReceiver) = file.take(ByteBuffer.wrap(take(name, parameters)))

    override suspend fun take(name: String, parameters: JsonObject): ByteArray {
        calls += "$name $parameters"
        if (name in files) {
            isAnswered.first { it }
            return files.getValue(name)
        }
        fun number(name: String) = parameters.getValue(name).jsonPrimitive.int
        val picture = if (name == "reading.picture") pageOf(number("page"), number("width")) else pictures[(parameters["address"] ?: parameters["path"])?.jsonPrimitive?.content]
        return picture ?: throw ClientFailure("There is no such picture.", "not_found", 404)
    }

    override fun <Value> watch(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Watched<Value> {
        // Whoever has asked for more of a list gets that many parts, and begins with one again the next time.
        var parts = 1
        val values = states[name]?.map { json.decodeFromJsonElement(value, it) }
            ?: version.map {
                val asked = if (parts == 1) parameters else JsonObject(parameters + ("parts" to JsonPrimitive(parts)))
                json.decodeFromJsonElement(value, served.getValue(name)(asked))
            }.takeIf { name in served }
            ?: flow { throw ClientFailure("The client core has no state $name.", "unknown_name") }
        val watch = "$name $parameters"
        val ended = ends.filter { it.first == name }.map { (_, code) -> throw ClientFailure("It has ended.", code) }
        val whole = flow {
            for (beginning in beginningsOf(name, parameters)) emit(json.decodeFromJsonElement(value, beginning))
            isAnswered.first { it }
            emitAll(values)
        }
        val counted = merge(whole, ended).onStart {
            followed += name
            following += watch
            parts = 1
        }.onCompletion { following -= watch }
        return Watched(
            counted,
            retry = { calls += "$name retry" },
            refresh = { calls += "$name refresh" },
            more = {
                calls += "$name more"
                parts++
                changed()
            },
            show = { calls += "$name show" },
            hide = { calls += "$name hide" },
        )
    }

    /**
     * What the core says of a state before its value is whole, each time that somebody begins to follow it: one that is read
     * from the server is loading, and these members come after the rest of the value.
     */
    private fun beginningsOf(name: String, parameters: JsonObject): List<JsonElement> {
        val loading = listOf(LOADING).takeIf { name in served }.orEmpty()
        val late = LATE[name] ?: return loading
        val whole = (states[name]?.value ?: served[name]?.invoke(parameters)) as? JsonObject ?: return loading
        val value = whole["value"] as? JsonObject ?: return loading
        return loading + JsonObject(whole + ("value" to JsonObject(value + late.associateWith { JsonNull })))
    }

    private companion object {
        val LOADING = json.parseToJsonElement("""{"rows":[],"value":null,"total":0,"loading":true}""")
        val LATE = mapOf("library.mediaTypes" to listOf("filled"), "series.series" to listOf("opensAt", "nextEpisode"))
    }
}
