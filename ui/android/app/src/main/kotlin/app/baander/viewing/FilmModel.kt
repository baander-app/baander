package app.baander.viewing

import androidx.activity.compose.LocalActivity
import androidx.compose.runtime.Composable
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.Stable
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.lifecycle.compose.LifecycleStartEffect
import androidx.navigation3.runtime.NavBackStack
import androidx.navigation3.runtime.NavKey
import app.baander.Page
import app.baander.core.ClientCore
import app.baander.core.Item
import app.baander.core.News
import app.baander.core.Shown
import app.baander.core.WhileSeen
import app.baander.core.call
import app.baander.core.failing
import app.baander.core.perform
import app.baander.core.shown
import app.baander.core.watch
import kotlin.time.Duration
import kotlin.time.Duration.Companion.seconds
import kotlinx.serialization.Serializable

/** The state `video`: what the video player of this device has open. */
@Serializable
data class Video(
    val open: Boolean = false,
    val videoId: String = "",
    val titleKind: String = "",
    val titleId: String = "",
    val title: String = "",
    val error: String = "",
    val state: String = "",
    val waiting: Boolean = false,
    val reconnecting: Boolean = false,
    val bufferedUntil: Double = 0.0,
    val audioTracks: List<Choice> = emptyList(),
    val audioTrack: String = "",
    val subtitleTracks: List<Choice> = emptyList(),
    val subtitleTrack: String = "",
    val qualities: List<Choice> = emptyList(),
    val quality: String = "",
    val delivery: String = "",
    val canSkipIntro: Boolean = false,
    val notice: String = "",
    val question: String = "",
    val nextEpisode: NextEpisode? = null,
) {
    @Serializable
    data class Choice(val key: String, val label: String = "")

    @Serializable
    data class NextEpisode(val title: String = "", val seconds: Int = 0)

    val hasFailed get() = error.isNotEmpty() || state == "error"

    /** Also while it is on its way to the first picture. */
    val plays get() = open && !hasFailed && question.isEmpty() && state != "paused" && state != "ended"

    /** Null for an extra, which has no page of its own. */
    val shownTitle get() = Title(titleKind, titleId).takeIf { open && titleId.isNotEmpty() && titleKind in listOf("movie", "episode") }
}

/** A movie or an episode, as the core names it. Android keeps it for the page. */
data class Title(val kind: String, val id: String) : java.io.Serializable {
    val isEpisode get() = kind == "episode"
}

/** The film or the episode that is open on this device, and what a person does with it. */
@Stable
class FilmModel(private val core: ClientCore, private val news: News) {
    /** Null until the core has told of it. */
    var video by mutableStateOf<Video?>(null)
        private set
    var position by mutableStateOf(Duration.ZERO)
        private set
    var length by mutableStateOf(Duration.ZERO)
        private set

    /** How far the film is loaded. It grows every second, and only the bar with the position shows it. */
    var loaded by mutableStateOf(Duration.ZERO)
        private set

    /** The notice that a person has had the time to read. The core keeps it until they choose another track. */
    private var read by mutableStateOf("")
    val notice get() = video?.notice.orEmpty().takeIf { it != read }.orEmpty()

    private var facts: Pair<Title, Shown>? = null

    /** The episodes beside the one that is open, and nothing for a movie. */
    var neighbours = Neighbours()
        private set

    /** What the server knows of the [title], such as its text and where the person left it. */
    fun factsOf(title: Title): Shown = facts?.takeIf { it.first == title }?.second ?: run {
        if (title.isEpisode) core.shown("series.episode", "episodeId" to title.id) else core.shown("movies.movie", "movieId" to title.id)
    }.also {
        facts = title to it
        neighbours = Neighbours()
    }

    /**
     * Follows the player. [onOpen] is told of a film that begins here or goes on, also when another device has asked for
     * that, and [onClose] of one that has ended for this device.
     */
    suspend fun follow(onOpen: () -> Unit, onClose: () -> Unit) = core.watch<Video>("video").failing { Video() }.collect { now ->
        val before = video
        loaded = now.bufferedUntil.seconds
        video = now.copy(bufferedUntil = 0.0)
        if (now.notice != read) read = ""
        when {
            now.plays && before?.plays != true -> onOpen()
            now.open && before?.open == false -> onOpen()
            !now.open && before?.open == true -> onClose()
        }
    }

    suspend fun followPosition() = core.watch<Item>("playback.position").failing { Item() }.collect { position = it.number("position").seconds }

    suspend fun followLength() = core.watch<Item>("playback").failing { Item() }.collect { length = it.number("duration").seconds }

    fun playOrPause() = tell(if (video?.plays == true) "playback.pause" else "playback.play")

    fun seek(place: Duration) {
        // The next step of a key counts from here, before the core has told of it.
        position = place
        tell("playback.seek", "position" to place.inWholeMilliseconds / 1000.0)
    }

    fun move(by: Duration) = seek((position + by).coerceIn(Duration.ZERO, length))

    fun selectAudio(key: String) = tell("video.selectAudio", "key" to key)
    fun selectSubtitle(key: String) = tell("video.selectSubtitle", "key" to key)
    fun selectQuality(key: String) = tell("video.selectQuality", "quality" to key)
    fun skipIntro() = tell("video.skipIntro")
    fun cancelCountdown() = tell("video.cancelCountdown")
    fun retry() = tell("video.retry")
    fun playAnyway() = tell("video.playAnyway")
    fun close() = tell("video.close")

    fun dismissNotice() {
        read = video?.notice.orEmpty()
    }

    /** The person has left the page. The film stays where it is, unless there is nothing to come back to. */
    fun leave() {
        val left = video?.takeIf { it.open } ?: return
        if (left.hasFailed || left.state == "ended") return close()
        if (left.nextEpisode != null) cancelCountdown()
        if (left.plays) tell("playback.pause")
    }

    /** Nobody sees the app any more, and a film that plays is paused by the playback service. After its end the next episode would begin. */
    fun hide() {
        val hidden = video ?: return
        if (hidden.state == "ended" && hidden.nextEpisode != null) cancelCountdown()
    }

    /** Throws a ClientFailure. */
    suspend fun readNeighbours(title: Item) {
        if (title.text("seasonKey").isNotEmpty()) neighbours = core.call("series.neighbours", "episode" to title.json)
    }

    private fun tell(name: String, vararg parameters: Pair<String, Any?>) {
        news.work { core.perform(name, *parameters) }
    }
}

/** Opens the page of a film when one begins on this device, and closes it with the film. */
@Composable
fun FilmDoor(film: FilmModel, pages: NavBackStack<NavKey>) {
    WhileSeen(film) {
        film.follow(
            onOpen = { if (Page.Film !in pages) pages.add(Page.Film) },
            onClose = { pages.remove(Page.Film) },
        )
    }
    val activity = LocalActivity.current
    LifecycleStartEffect(film) {
        onStopOrDispose { if (activity?.isChangingConfigurations != true) film.hide() }
    }
    LaunchedEffect(film, pages) {
        var wasThere = false
        snapshotFlow { Page.Film in pages }.collect { isThere ->
            if (wasThere && !isThere) film.leave()
            wasThere = isThere
        }
    }
}
