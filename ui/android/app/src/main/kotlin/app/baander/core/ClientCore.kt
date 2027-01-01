package app.baander.core

import app.baander.client.BaanderClient
import app.baander.client.Bytes
import app.baander.client.FileReceiver
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.flow.Flow
import kotlinx.coroutines.flow.conflate
import kotlinx.coroutines.flow.flowOn
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.withContext
import kotlinx.serialization.DeserializationStrategy
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.JsonElement
import kotlinx.serialization.json.JsonNull
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.serializer

/**
 * The client core as the pages use it: operations and states by the names in the README of
 * packages/baander-client-core. A test answers in its place.
 */
interface ClientCore {
    /** Carries out an operation, or reads the present value of a state. It throws a ClientFailure. */
    suspend fun <Value> call(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Value

    /** An operation on [bytes], with what it answers. */
    suspend fun give(name: String, parameters: JsonObject, bytes: ByteArray): JsonElement

    /** Reads bytes, such as a picture. */
    suspend fun take(name: String, parameters: JsonObject): ByteArray

    /** Reads a file. The [file] takes its bytes as they arrive, on another thread, and has all of them when this returns. */
    suspend fun receive(name: String, parameters: JsonObject, file: FileReceiver)

    /** Follows a state. Whoever is slow gets its newest value only. */
    fun <Value> watch(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Watched<Value>
}

/** The values of a state, with what a page can ask of it. */
class Watched<Value>(
    values: Flow<Value>,
    /** Reads again after a failure and says so. */
    val retry: () -> Unit,
    val refresh: () -> Unit,
    /** Reads the next part of a list too. */
    val more: () -> Unit = {},
    /** The page of this state can be seen again, or not any more, although somebody goes on to follow it. */
    val show: () -> Unit = {},
    val hide: () -> Unit = {},
) : Flow<Value> by values

suspend inline fun <reified Value> ClientCore.call(name: String, vararg parameters: Pair<String, Any?>): Value =
    call(name, parametersOf(*parameters), serializer())

suspend fun ClientCore.perform(name: String, vararg parameters: Pair<String, Any?>) = perform(name, parametersOf(*parameters))

suspend fun ClientCore.perform(name: String, parameters: JsonObject) {
    call(name, parameters, JsonElement.serializer())
}

inline fun <reified Value> ClientCore.watch(name: String, vararg parameters: Pair<String, Any?>): Watched<Value> =
    watch(name, parametersOf(*parameters), serializer())

/** One that is null is left out. */
fun parametersOf(vararg parameters: Pair<String, Any?>): JsonObject =
    JsonObject(parameters.toMap().filterValues { it != null }.mapValues { (_, value) -> jsonOf(value) })

private fun jsonOf(value: Any?): JsonElement = when (value) {
    null -> JsonNull
    is JsonElement -> value
    is Boolean -> JsonPrimitive(value)
    is Number -> JsonPrimitive(value)
    is List<*> -> kotlinx.serialization.json.JsonArray(value.map(::jsonOf))
    else -> JsonPrimitive("$value")
}

class RunningCore(private val client: BaanderClient) : ClientCore {
    override suspend fun <Value> call(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Value {
        val answer = client.call<JsonElement, JsonObject>(name, parameters)
        return withContext(Dispatchers.Default) { json.decodeFromJsonElement(value, answer) }
    }

    override suspend fun give(name: String, parameters: JsonObject, bytes: ByteArray): JsonElement =
        client.upload<JsonElement, JsonObject>(name, parameters, Bytes(bytes, "application/octet-stream"))

    override suspend fun take(name: String, parameters: JsonObject): ByteArray = client.bytes(name, parameters).data
    override suspend fun receive(name: String, parameters: JsonObject, file: FileReceiver) = client.receive(name, parameters, file)

    override fun <Value> watch(name: String, parameters: JsonObject, value: DeserializationStrategy<Value>): Watched<Value> {
        val watch = client.watch<JsonElement, JsonObject>(name, parameters)
        val values = watch.map { json.decodeFromJsonElement(value, it) }.flowOn(Dispatchers.Default).conflate()
        return Watched(values, watch::retry, watch::refresh, watch::more, watch::show, watch::hide)
    }
}

/** How the values of the core are read, here and in tests. */
val json = Json { ignoreUnknownKeys = true }
