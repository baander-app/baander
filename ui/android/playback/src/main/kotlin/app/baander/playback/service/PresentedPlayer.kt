package app.baander.playback.service

import android.content.Context
import android.net.Uri
import android.os.Looper
import android.os.SystemClock
import androidx.media3.common.MediaItem
import androidx.media3.common.MediaMetadata
import androidx.media3.common.Player
import androidx.media3.common.SimpleBasePlayer
import app.baander.playback.R
import com.google.common.util.concurrent.Futures
import com.google.common.util.concurrent.ListenableFuture
import kotlin.math.abs
import kotlin.math.roundToLong
import kotlin.time.Duration.Companion.milliseconds
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.flow.distinctUntilChanged
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.flow.map
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull

/**
 * The core's music as the player of a media session. It plays nothing itself: it shows what the [keeper] says and passes
 * on what a person asks for with Android's controls. It works on the main thread, as the session does, and follows the
 * keeper as long as the [scope] lasts.
 */
internal class PresentedPlayer(private val context: Context, private val keeper: PlaybackKeeper, private val scope: CoroutineScope) :
    SimpleBasePlayer(Looper.getMainLooper()) {
    /** Where the music stood, in seconds, and when. */
    private class Place(val seconds: Double, val moves: Boolean) {
        private val at = SystemClock.elapsedRealtime()
        val now get() = seconds + if (moves) (SystemClock.elapsedRealtime() - at) / 1000.0 else 0.0
    }

    /** The part of the queue around the current song, which begins at the queue's index [first]. */
    private class Part(val first: Int, val current: Int, val items: List<MediaItemData>)

    private var shown = keeper.shown.value
    private var queue = Queue()
    private var place = Place(0.0, moves = false)

    init {
        scope.launch {
            keeper.shown.collect {
                val isAnother = it.music?.id != shown.music?.id
                shown = it
                place = placeAt(if (isAnother) 0.0 else place.now)
                invalidateState()
            }
        }
        scope.launch {
            keeper.queue.collect {
                queue = it
                invalidateState()
            }
        }
        scope.launch {
            // A new watch begins with the place of the new song.
            keeper.shown.map { it.music?.id }.distinctUntilChanged().collectLatest { song ->
                if (song != null) keeper.position.collect { follow(it.position) }
            }
        }
    }

    private fun placeAt(seconds: Double) = Place(seconds, moves = shown.wants && !shown.waits)

    /** Android counts on by itself and only has to hear of a jump. */
    private fun follow(seconds: Double) {
        val isJump = abs(seconds - place.now) > JUMP_SECONDS
        place = placeAt(seconds)
        if (isJump) invalidateState()
    }

    override fun getState(): State {
        val state = State.Builder().setAvailableCommands(commands()).setPlayWhenReady(shown.wants, PLAY_WHEN_READY_CHANGE_REASON_USER_REQUEST)
        if (shown.isNothing) return state.build()
        val part = part()
        return state.setPlaylist(part.items)
            .setCurrentMediaItemIndex(part.current)
            .setPlaybackState(if (shown.waits) STATE_BUFFERING else STATE_READY)
            .setContentPositionMs((place.now * 1000).roundToLong())
            .build()
    }

    private fun commands(): Player.Commands = Player.Commands.Builder()
        .addAll(COMMAND_PLAY_PAUSE, COMMAND_STOP, COMMAND_GET_CURRENT_MEDIA_ITEM, COMMAND_GET_TIMELINE, COMMAND_GET_METADATA, COMMAND_RELEASE)
        .addIf(COMMAND_SEEK_IN_CURRENT_MEDIA_ITEM, shown.music?.canSeek == true)
        .apply {
            if (shown.music?.canSkip != true) return@apply
            addAll(COMMAND_SEEK_TO_NEXT, COMMAND_SEEK_TO_NEXT_MEDIA_ITEM, COMMAND_SEEK_TO_PREVIOUS, COMMAND_SEEK_TO_PREVIOUS_MEDIA_ITEM)
            add(COMMAND_SEEK_TO_MEDIA_ITEM)
        }
        .build()

    // What Android shows

    private fun part(): Part {
        val music = shown.music ?: return Part(0, 0, listOf(placeholder()))
        val songs = queue.tracks
        // A station plays beside the queue, and so does the music of a party.
        if (songs.getOrNull(queue.index)?.publicId != music.id) return Part(0, 0, listOf(itemOf(music)))
        val places = (queue.index - SONGS_BEFORE).coerceAtLeast(0)..(queue.index + SONGS_AFTER).coerceAtMost(songs.lastIndex)
        // A queue can hold a song twice, and each item needs a name of its own.
        val names = mutableSetOf(music.id)
        val items = places.map { place ->
            val song = songs[place]
            if (place == queue.index) itemOf(music) else itemOf(song, if (names.add(song.publicId)) song.publicId else "${song.publicId} $place")
        }
        return Part(places.first, queue.index - places.first, items)
    }

    private fun itemOf(music: Playback): MediaItemData {
        val metadata = MediaMetadata.Builder().setTitle(music.title).setArtist(music.subtitle).setAlbumTitle(music.album)
            .setMediaType(if (music.live) MediaMetadata.MEDIA_TYPE_RADIO_STATION else MediaMetadata.MEDIA_TYPE_MUSIC)
            .setArtworkUri(music.artworkUrl.ifEmpty { null }?.let(Uri::parse))
        return item(music.id, music.id, metadata)
            .setLiveConfiguration(if (music.live) MediaItem.LiveConfiguration.UNSET else null)
            .setIsSeekable(music.canSeek)
            .apply { if (music.duration > 0) setDurationUs((music.duration * 1_000_000).roundToLong()) }
            .build()
    }

    private fun itemOf(song: Queue.Track, name: String): MediaItemData =
        item(name, song.publicId, MediaMetadata.Builder().setTitle(song.title).setArtist(song.artistName).setAlbumTitle(song.albumName)).build()

    private fun placeholder(): MediaItemData {
        val title = if (shown.reason == Shown.Reason.MOVES) R.string.playback_moves else R.string.playback_starts
        return item("placeholder", "placeholder", MediaMetadata.Builder().setTitle(context.getString(title))).build()
    }

    private fun item(name: String, id: String, metadata: MediaMetadata.Builder) = MediaItemData.Builder(name)
        .setMediaItem(MediaItem.Builder().setMediaId(id).setMediaMetadata(metadata.setIsPlayable(true).setIsBrowsable(false).build()).build())

    /** What is offered to play on, before there is anything to show. */
    fun itemFor(music: Playback): MediaItem = itemOf(music).mediaItem

    // What a person asks for

    override fun handleSetPlayWhenReady(playWhenReady: Boolean): ListenableFuture<*> {
        if (!playWhenReady) return answered(keeper::pause)
        keeper.play()
        return Futures.immediateVoidFuture()
    }

    override fun handleStop(): ListenableFuture<*> {
        keeper.putAway()
        return Futures.immediateVoidFuture()
    }

    override fun handleSeek(mediaItemIndex: Int, positionMs: Long, seekCommand: Int): ListenableFuture<*> {
        val part = part()
        return when (seekCommand) {
            COMMAND_SEEK_TO_NEXT, COMMAND_SEEK_TO_NEXT_MEDIA_ITEM -> answered(keeper::next)
            COMMAND_SEEK_TO_PREVIOUS, COMMAND_SEEK_TO_PREVIOUS_MEDIA_ITEM -> answered(keeper::previous)
            COMMAND_SEEK_TO_MEDIA_ITEM if mediaItemIndex != part.current -> answered { keeper.playAt(part.first + mediaItemIndex) }
            else -> {
                place = placeAt(positionMs.coerceAtLeast(0) / 1000.0)
                keeper.seek(place.seconds)
                Futures.immediateVoidFuture()
            }
        }
    }

    override fun handleRelease(): ListenableFuture<*> = Futures.immediateVoidFuture()

    /** Android shows what was asked for until the core has answered, so that no button flickers. */
    private fun answered(order: () -> Unit): ListenableFuture<*> {
        val before = shown
        order()
        return scope.future { withTimeoutOrNull(ANSWER_LIMIT) { keeper.shown.first { it != before } } }
    }

    private companion object {
        const val JUMP_SECONDS = 1.0
        const val SONGS_BEFORE = 10
        const val SONGS_AFTER = 90
        val ANSWER_LIMIT = 500.milliseconds
    }
}
