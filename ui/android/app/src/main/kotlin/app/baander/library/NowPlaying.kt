package app.baander.library

import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.failing
import app.baander.core.watch

/** What plays, here or on another device of the person. Nothing while the app has no player, whose names the core does not know then. */
@Stable
class NowPlaying(private val core: ClientCore, private val news: News) {
    private var playback by mutableStateOf(Item())

    fun isSong(id: String) = isCurrent("song", id)
    fun isStation(id: String) = isCurrent("station", id)

    private fun isCurrent(kind: String, id: String) = id.isNotEmpty() && playback.text("kind") == kind && playback.text("id") == id

    /** Tells also why songs were skipped, and that one plays above the quality limit. */
    suspend fun follow() = core.watch<Item>("playback").failing { Item() }.collect { next ->
        val message = next.text("message")
        if (message != playback.text("message")) news.tell(message)
        playback = next
    }
}
