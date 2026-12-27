package app.baander.core

import kotlinx.serialization.Serializable
import kotlinx.serialization.json.JsonArray
import kotlinx.serialization.json.JsonObject
import kotlinx.serialization.json.JsonPrimitive
import kotlinx.serialization.json.booleanOrNull
import kotlinx.serialization.json.contentOrNull
import kotlinx.serialization.json.doubleOrNull

/**
 * A row or a value of the client core, such as an album. What is played or changed goes back to the core as it came
 * from there, so nothing of it is left out here. A member that is missing or null reads as empty.
 */
@Serializable
@JvmInline
value class Item(val json: JsonObject = JsonObject(emptyMap())) {
    val id get() = text("publicId")
    val title get() = text("title").ifEmpty { text("name") }
    val artworkUrl get() = text("artworkUrl")

    fun text(name: String): String = (json[name] as? JsonPrimitive)?.contentOrNull.orEmpty()
    fun texts(name: String): List<String> = (json[name] as? JsonArray).orEmpty().mapNotNull { (it as? JsonPrimitive)?.contentOrNull }
    fun isTrue(name: String): Boolean = (json[name] as? JsonPrimitive)?.booleanOrNull == true
    fun number(name: String): Double = (json[name] as? JsonPrimitive)?.doubleOrNull ?: 0.0
    fun item(name: String): Item? = (json[name] as? JsonObject)?.let(::Item)
    fun items(name: String): List<Item> = (json[name] as? JsonArray).orEmpty().mapNotNull { (it as? JsonObject)?.let(::Item) }
}
