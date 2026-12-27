package app.baander.viewing

import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.Reading
import app.baander.core.call

/** The episodes on both sides of one. */
class Neighbours(val previous: Item? = null, val following: List<Item> = emptyList())

/** Those of this [episode] in its season, and in the season beside it where its own ends. */
suspend fun ClientCore.neighboursOf(episode: Item): Neighbours {
    val series = episode.text("seriesPublicId")
    val season = episode.text("seasonKey")
    val own = episodesOf(series, season)
    val place = own.indexOfFirst { it.id == episode.id }
    if (place < 0) return Neighbours()
    val previous = own.getOrNull(place - 1)
    val following = own.drop(place + 1)
    if (previous != null && following.isNotEmpty()) return Neighbours(previous, following)
    val beside = seasonsBeside(series, season)
    return Neighbours(
        previous ?: beside.first?.let { episodesOf(series, it).lastOrNull() },
        following.ifEmpty { beside.second?.let { episodesOf(series, it) }.orEmpty() },
    )
}

/** The seasons before and after this one. The specials have the number 0 and stand in no order with the others. */
private suspend fun ClientCore.seasonsBeside(series: String, season: String): Pair<String?, String?> {
    val seasons = call<Reading>("series.series", "seriesId" to series).value?.items("tabs").orEmpty()
        .filter { it.number("number") > 0 }.map { it.text("key") }
    val place = seasons.indexOf(season)
    return if (place < 0) null to null else seasons.getOrNull(place - 1) to seasons.getOrNull(place + 1)
}

private suspend fun ClientCore.episodesOf(series: String, season: String): List<Item> {
    val episodes = mutableListOf<Item>()
    var page = 1
    do {
        val part = call<Reading>("series.episodes", "seriesId" to series, "season" to season, "limit" to PART, "page" to page++)
        episodes += part.rows
    } while (part.rows.isNotEmpty() && episodes.size < part.total)
    return episodes.filter { it.text("playsVideoId").isNotEmpty() }
}

/** The server gives no more at once. */
private const val PART = 100
