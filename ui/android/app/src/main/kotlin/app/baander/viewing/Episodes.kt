package app.baander.viewing

import app.baander.core.Item
import kotlinx.serialization.Serializable

/** The episodes on both sides of one, as the core's `series.neighbours` finds them. */
@Serializable
class Neighbours(val previous: Item? = null, val following: List<Item> = emptyList())
