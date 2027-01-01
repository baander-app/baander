package app.baander.playback.service

import android.content.Context
import android.net.Uri
import android.os.Looper
import android.os.SystemClock
import androidx.media3.common.MediaItem
import androidx.media3.common.MediaMetadata
import androidx.media3.common.PlaybackParameters
import androidx.media3.common.Player
import androidx.media3.common.SimpleBasePlayer
import app.baander.playback.R
import com.google.common.util.concurrent.Futures
import com.google.common.util.concurrent.ListenableFuture
import kotlin.math.roundToLong
import kotlin.time.Duration.Companion.milliseconds
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.flow.first
import kotlinx.coroutines.launch
import kotlinx.coroutines.withTimeoutOrNull

/**
 * The core's music as the player of a media session. It plays nothing itself: it shows what the [keeper] says and passes
 * on what a person asks for with Android's controls. It works on the main thread, as the session does, and follows the
 * keeper as long as the [scope] lasts.
 */
internal class PresentedPlayer(private val context: Context, private val keeper: PlaybackKeeper, private val scope: CoroutineScope) :
    SimpleBasePlayer(Looper.getMainLooper()) {
    /** Where the music stood, in seconds, how many seconds of it play in one, and when that was. */
    private class Place(val seconds: Double, val pace: Double, val at: Long = SystemClock.elapsedRealtime()) {
        val now get() = seconds + (SystemClock.elapsedRealtime() - at) / 1000.0 * pace
    }

    /** The part of the queue around the current song, which begins at the queue's index [first]. */
    private class Part(val first: Int, val current: Int, val items: List<MediaItemData>)

    private var shown = Shown()
    private var queue = Queue()
    private var place = Place(0.0, pace = 0.0)

    init {
        scope.launch {
            keeper.shown.collect {
                val isTold = it.toldAt != shown.toldAt
                shown = it
                // The keeper can also hold the music, or let it go on, between two words of the core.
                place = if (isTold) Place(it.music?.position ?: 0.0, pace, it.toldAt) else Place(place.now, pace)
                invalidateState()
            }
        }
        scope.launch {
            keeper.queue.collect {
                queue = it
                invalidateState()
            }
        }
    }

    private val rate get() = shown.music?.rate ?: 1.0
    private val pace get() = if (shown.wants && !shown.waits) rate else 0.0

    override fun getState(): State {
        val state = State.Builder().setAvailableCommands(commands()).setPlayWhenReady(shown.wants, PLAY_WHEN_READY_CHANGE_REASON_USER_REQUEST)
        if (shown.isNothing) return state.build()
        val part = part()
        return state.setPlaylist(part.items)
            .setCurrentMediaItemIndex(part.current)
            .setPlaybackState(if (shown.waits) STATE_BUFFERING else STATE_READY)
            .setPlaybackParameters(PlaybackParameters(rate.toFloat()))
            .setSeekBackIncrementMs(SKIP_BACK_MILLIS)
            .setSeekForwardIncrementMs(SKIP_FORWARD_MILLIS)
            .setContentPositionMs((place.now * 1000).roundToLong())
            .build()
    }

    private fun commands(): Player.Commands = Player.Commands.Builder()
        .addAll(COMMAND_PLAY_PAUSE, COMMAND_STOP, COMMAND_GET_CURRENT_MEDIA_ITEM, COMMAND_GET_TIMELINE, COMMAND_GET_METADATA, COMMAND_RELEASE)
        .addIf(COMMAND_SEEK_IN_CURRENT_MEDIA_ITEM, shown.music?.canSeek == true)
        .apply {
            val music = shown.music ?: return@apply
            val hasPlaces = music.isSpoken && music.canSeek
            if (hasPlaces) addAll(COMMAND_SEEK_BACK, COMMAND_SEEK_FORWARD, COMMAND_SET_SPEED_AND_PITCH)
            // Without chapters a book goes back to its beginning.
            if (music.canSkip || hasPlaces) addAll(COMMAND_SEEK_TO_PREVIOUS, COMMAND_SEEK_TO_PREVIOUS_MEDIA_ITEM)
            if (music.canSkip) addAll(COMMAND_SEEK_TO_NEXT, COMMAND_SEEK_TO_NEXT_MEDIA_ITEM, COMMAND_SEEK_TO_MEDIA_ITEM)
        }
        .build()

    // What Android shows

    private fun part(): Part {
        val music = shown.music ?: return Part(0, 0, listOf(placeholder()))
        val songs = queue.tracks
        // A station and a book play beside the queue, and so does the music of a party.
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
        val getting = shown.getting?.takeIf { it.item == music.id }
        // Android's controls show the title and the artist, and nothing else.
        val (artist, album) = if (getting == null) music.subtitle to music.album else getting.text to music.subtitle
        val metadata = MediaMetadata.Builder().setTitle(music.title).setArtist(artist).setAlbumTitle(album)
            .setMediaType(typeOf(music))
            .setArtworkUri(music.artworkUrl.ifEmpty { null }?.let(Uri::parse))
        return item(music.id, music.id, metadata)
            .setLiveConfiguration(if (music.live) MediaItem.LiveConfiguration.UNSET else null)
            .setIsSeekable(music.canSeek)
            .apply { if (music.duration > 0) setDurationUs((music.duration * 1_000_000).roundToLong()) }
            .build()
    }

    private fun typeOf(music: Playback) = when {
        music.live -> MediaMetadata.MEDIA_TYPE_RADIO_STATION
        music.episode -> MediaMetadata.MEDIA_TYPE_PODCAST_EPISODE
        music.isSpoken && music.chapter.isNotEmpty() -> MediaMetadata.MEDIA_TYPE_AUDIO_BOOK_CHAPTER
        music.isSpoken -> MediaMetadata.MEDIA_TYPE_AUDIO_BOOK
        else -> MediaMetadata.MEDIA_TYPE_MUSIC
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

    override fun handleSetPlaybackParameters(playbackParameters: PlaybackParameters): ListenableFuture<*> =
        answered { keeper.setRate(playbackParameters.speed.toDouble()) }

    override fun handleSeek(mediaItemIndex: Int, positionMs: Long, seekCommand: Int): ListenableFuture<*> {
        val part = part()
        return when (seekCommand) {
            COMMAND_SEEK_TO_NEXT, COMMAND_SEEK_TO_NEXT_MEDIA_ITEM -> answered(keeper::next)
            COMMAND_SEEK_TO_PREVIOUS, COMMAND_SEEK_TO_PREVIOUS_MEDIA_ITEM -> answered(keeper::previous)
            // They lead into another chapter too, which the position in this one cannot say.
            COMMAND_SEEK_BACK -> answered(keeper::skipBack)
            COMMAND_SEEK_FORWARD -> answered(keeper::skipForward)
            COMMAND_SEEK_TO_MEDIA_ITEM if mediaItemIndex != part.current -> answered { keeper.playAt(part.first + mediaItemIndex) }
            else -> {
                place = Place(positionMs.coerceAtLeast(0) / 1000.0, pace)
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
        /** The skips of the client core. */
        const val SKIP_BACK_MILLIS = 15_000L
        const val SKIP_FORWARD_MILLIS = 30_000L
        const val SONGS_BEFORE = 10
        const val SONGS_AFTER = 90
        val ANSWER_LIMIT = 500.milliseconds
    }
}
