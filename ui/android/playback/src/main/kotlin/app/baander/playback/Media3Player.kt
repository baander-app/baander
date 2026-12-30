package app.baander.playback

import android.content.Context
import android.net.Uri
import android.os.Handler
import android.os.Looper
import android.os.SystemClock
import androidx.media3.common.AudioAttributes
import androidx.media3.common.C
import androidx.media3.common.MediaItem
import androidx.media3.common.PlaybackException
import androidx.media3.common.PlaybackParameters
import androidx.media3.common.Player
import androidx.media3.common.Timeline
import androidx.media3.common.util.Util
import androidx.media3.datasource.DataSource
import androidx.media3.datasource.DataSpec
import androidx.media3.datasource.HttpDataSource.InvalidResponseCodeException
import androidx.media3.datasource.ResolvingDataSource
import androidx.media3.datasource.TransferListener
import androidx.media3.datasource.okhttp.OkHttpDataSource
import androidx.media3.exoplayer.DefaultRenderersFactory
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.analytics.AnalyticsListener
import androidx.media3.exoplayer.audio.AudioSink
import androidx.media3.exoplayer.audio.DefaultAudioSink
import androidx.media3.exoplayer.hls.HlsMediaSource
import androidx.media3.exoplayer.source.MediaSource
import androidx.media3.exoplayer.source.ProgressiveMediaSource
import androidx.media3.exoplayer.upstream.DefaultLoadErrorHandlingPolicy
import androidx.media3.exoplayer.upstream.LoadErrorHandlingPolicy.LoadErrorInfo
import app.baander.client.BufferId
import app.baander.client.ItemId
import app.baander.client.MediaPlaying
import app.baander.client.PlayerAbility
import app.baander.client.PlayerEvents
import app.baander.client.PlayerEvents.End
import app.baander.client.PlayerItem
import app.baander.client.PlayerItem.Source
import app.baander.client.ServiceException
import app.baander.client.SoundStage
import app.baander.client.SubtitleFile
import app.baander.client.TrackChoice
import app.baander.playback.sound.SoundStages
import app.baander.playback.video.Film
import app.baander.playback.video.FilmPlayer
import java.io.IOException
import java.nio.ByteBuffer
import kotlin.math.roundToLong
import okhttp3.Call

/**
 * ExoPlayer as the player of the client core. It works on the client's [looper], where ExoPlayer reports too. Only the
 * constructor, [film] and [close] take any thread.
 *
 * Music and films have an ExoPlayer each, because the sound of a film goes to the output by another way. An item of
 * one ends that of the other.
 *
 * It asks for no audio focus and does not notice unplugged headphones. Both change what the core says is playing, so the
 * playback service hears of them and tells the core.
 */
class Media3Player(context: Context, private val looper: Looper, http: Call.Factory, private val sound: SoundStages? = null) :
    MediaPlaying, AutoCloseable {
    private class Entry(val item: PlayerItem, val reports: ItemReports) {
        var level = item.level
        var hasStarted = false
        var isSettled = false
        var isOver = false
        var waits = false
        var durationMillis = C.TIME_UNSET

        /** Where a broadcast stood when it started here. */
        var originMillis = 0L
    }

    override val abilities: Set<PlayerAbility> = setOfNotNull(
        PlayerAbility.FOLLOWING_ITEMS,
        PlayerAbility.GAPLESS,
        PlayerAbility.PROCESSING.takeIf { sound != null },
        PlayerAbility.TRACK_SELECTION,
        PlayerAbility.SUBTITLES,
    )

    internal val films = FilmPlayer(context, looper, http)

    /** What a page shows of the film that plays. */
    val film: Film get() = films.film

    private val folder = context.cacheDir
    private val files = mutableMapOf<BufferId, GrowingFile>()
    private val network: DataSource.Factory = OkHttpDataSource.Factory(http).let { ResolvingDataSource.Factory(it, StationPlaylists(it)) }

    /** What ExoPlayer has in its list, in the same order. The first one is the current one. */
    private val entries = mutableListOf<Entry>()

    /** The item before the current one. The core goes on naming it until the news that the player moved on has reached it. */
    private var passed: ItemId? = null

    private var volume = 1.0
    private var isMuted = false
    private var outputRate: Int? = null

    internal val exo = ExoPlayer.Builder(context, Renderers(context, sound))
        .setLooper(looper)
        .setAudioAttributes(MUSIC, /* handleAudioFocus = */ false)
        // Android may pass on to its maker what it is told of each song.
        .setUsePlatformDiagnostics(false)
        .build()

    private val handler = Handler(looper)
    private val tick = object : Runnable {
        override fun run() {
            if (!exo.isPlaying) return
            started()?.run { reports.position(secondsOf(this)) }
            handler.postDelayed(this, POSITION_EVERY_MILLIS)
        }
    }

    init {
        exo.addListener(object : Player.Listener {
            override fun onEvents(player: Player, events: Player.Events) {
                follow()
                if (events.contains(Player.EVENT_IS_PLAYING_CHANGED)) {
                    handler.removeCallbacks(tick)
                    tick.run()
                }
            }
        })
        exo.addAnalyticsListener(object : AnalyticsListener {
            // The file can name another rate than its decoder puts out, which is the one that the sound stages are made for.
            override fun onAudioTrackInitialized(eventTime: AnalyticsListener.EventTime, audioTrackConfig: AudioSink.AudioTrackConfig) {
                outputRate = audioTrackConfig.sampleRate
                // The output for the next song can be there just before the player moves on to it.
                val item = windowOf(eventTime.timeline, eventTime.windowIndex)?.mediaItem?.mediaId
                started()?.takeIf { it.item.id.toString() == item }?.reports?.sampleRate(audioTrackConfig.sampleRate)
            }
        })
    }

    // What the core orders

    override fun open(item: PlayerItem, paused: Boolean, events: PlayerEvents) {
        val reports = ReportsToClient(events)
        if (item.isVideo) openFilm(item, paused, reports) else open(item, paused, reports)
    }

    internal fun openFilm(item: PlayerItem, paused: Boolean, reports: FilmReports) {
        stopMusic()
        films.open(item, paused, reports)
    }

    internal fun open(item: PlayerItem, paused: Boolean, reports: ItemReports) {
        films.close()
        val entry = Entry(item, reports)
        entries.clear()
        entries += entry
        passed = null
        sound?.apply(item.id, item.sound)
        exo.playWhenReady = !paused
        exo.setMediaSource(sourceOf(entry, whole = item.start > 0), millisOf(item.start))
        writeVolume()
        exo.prepare()
    }

    override fun append(item: PlayerItem, events: PlayerEvents) = append(item, ReportsToClient(events))

    internal fun append(item: PlayerItem, reports: ItemReports): Boolean {
        if (entries.isEmpty() || item.isVideo) return false
        val entry = Entry(item, reports)
        entries += entry
        sound?.apply(item.id, item.sound)
        exo.addMediaSource(sourceOf(entry, whole = false))
        return true
    }

    override fun dropFollowing() {
        if (entries.size < 2) return
        entries.subList(1, entries.size).clear()
        exo.removeMediaItems(1, exo.mediaItemCount)
    }

    override fun close(item: ItemId) {
        if (films.plays(item)) films.close() else if (isCurrent(item)) stopMusic()
    }

    private fun stopMusic() {
        entries.clear()
        passed = null
        exo.stop()
        exo.clearMediaItems()
    }

    override fun setPaused(item: ItemId, paused: Boolean) {
        if (films.plays(item)) films.setPaused(paused) else if (isCurrent(item)) exo.playWhenReady = !paused
    }

    private fun isCurrent(item: ItemId) = entries.isNotEmpty() && (item == entries.first().item.id || item == passed)

    override fun seek(item: ItemId, seconds: Double) {
        if (films.plays(item)) return films.seek(seconds)
        val entry = find(item) ?: return
        entry.isSettled = false
        if (cannotBeginAt(seconds, entry)) {
            giveUp(entry)
        } else if (entry.item.source is Source.Buffer && !exo.isCurrentMediaItemSeekable) {
            // It was opened while it grew. As a whole file it has a length, with which ExoPlayer can jump in it.
            exo.addMediaSource(1, sourceOf(entry, whole = true))
            exo.seekTo(1, millisOf(seconds))
            exo.removeMediaItem(0)
        } else {
            exo.seekTo(millisOf(seconds))
        }
    }

    /** In a file that names no places ExoPlayer begins at 0, wherever it is told to. */
    private fun cannotBeginAt(seconds: Double, entry: Entry) =
        seconds > 0 && entry.item.source is Source.Address && !exo.isCurrentMediaItemSeekable

    /** The core asks the server for another version of the file then, and keeps the place. */
    private fun giveUp(entry: Entry) {
        exo.stop()
        entry.end(End.FAILED)
    }

    override fun position(item: ItemId): Double = if (films.plays(item)) films.position() else find(item)?.let(::secondsOf) ?: 0.0

    override fun setLevel(item: ItemId, level: Double) {
        if (films.plays(item)) return films.setLevel(level)
        find(item)?.level = level
        writeVolume()
    }

    override fun setSound(item: ItemId, sound: List<SoundStage>) {
        this.sound?.apply(item, sound)
    }

    override fun selectTrack(item: ItemId, track: TrackChoice): Boolean = films.plays(item) && films.selectTrack(track)

    override fun showSubtitleFile(item: ItemId, file: SubtitleFile): Boolean = films.plays(item) && films.showSubtitleFile(file)

    override fun hideSubtitleFile(item: ItemId) {
        if (films.plays(item)) films.hideSubtitleFile()
    }

    override fun setSubtitleDelay(item: ItemId, seconds: Double) {
        if (films.plays(item)) films.setSubtitleDelay(seconds)
    }

    override fun setVolume(volume: Double) {
        films.setVolume(volume)
        this.volume = volume
        writeVolume()
    }

    override fun setMuted(muted: Boolean) {
        films.setMuted(muted)
        isMuted = muted
        writeVolume()
    }

    private fun writeVolume() {
        val level = entries.firstOrNull()?.level ?: 1.0
        exo.volume = if (isMuted) 0f else (volume * level).toFloat()
    }

    override fun setSpeed(speed: Double) {
        films.setSpeed(speed)
        exo.playbackParameters = PlaybackParameters(speed.toFloat())
    }

    override fun add(bytes: ByteBuffer, buffer: BufferId) {
        try {
            files[buffer]?.add(bytes)
        } catch (failure: IOException) {
            throw ServiceException("There is no room on this device for the converted song.", failure)
        }
    }

    override fun empty(buffer: BufferId) {
        files[buffer]?.empty()
    }

    override fun end(buffer: BufferId, whole: Boolean) {
        files[buffer]?.end(whole)
    }

    override fun drop(buffer: BufferId) {
        files.remove(buffer)?.drop()
    }

    /** Ends what plays and lets go of the sound output and the buffers. The client has ended before. */
    override fun close() {
        if (looper.isCurrentThread) release() else handler.post(::release)
    }

    private fun release() {
        films.close()
        entries.clear()
        exo.release()
        files.values.forEach(GrowingFile::drop)
        files.clear()
    }

    // What ExoPlayer is to play

    private fun sourceOf(entry: Entry, whole: Boolean): MediaSource {
        val media = MediaItem.Builder().setMediaId(entry.item.id.toString())
        return when (val source = entry.item.source) {
            is Source.Address -> {
                val uri = Uri.parse(source.url)
                val arrivals = Arrivals(entry)
                val network = DataSource.Factory { network.createDataSource().apply { addTransferListener(arrivals) } }
                val factory = if (Util.inferContentType(uri) == C.CONTENT_TYPE_HLS) HlsMediaSource.Factory(network) else progressive(network)
                factory.createMediaSource(media.setUri(uri).build())
            }
            is Source.Buffer -> {
                val file = files.getOrPut(source.id) { GrowingFile(folder) }
                progressive { GrowingFileSource(file, whole, entry.reports::needsBuffer) }
                    .createMediaSource(media.setUri("buffer:${source.id}").build())
            }
        }
    }

    private fun progressive(data: DataSource.Factory) =
        ProgressiveMediaSource.Factory(data, SongExtractors()).setLoadErrorHandlingPolicy(Retries)

    /** Tells once a second that an item that opens or waits is getting its bytes. ExoPlayer reads them on a thread of its own. */
    private inner class Arrivals(private val entry: Entry) : TransferListener {
        @Volatile
        private var toldMillis = 0L

        override fun onBytesTransferred(source: DataSource, dataSpec: DataSpec, isNetwork: Boolean, bytesTransferred: Int) {
            val now = SystemClock.elapsedRealtime()
            if (!isNetwork || now - toldMillis < ARRIVALS_EVERY_MILLIS) return
            toldMillis = now
            handler.post { if (!entry.isOver && (!entry.hasStarted || entry.waits)) entry.reports.loading() }
        }

        override fun onTransferInitializing(source: DataSource, dataSpec: DataSpec, isNetwork: Boolean) {}
        override fun onTransferStart(source: DataSource, dataSpec: DataSpec, isNetwork: Boolean) {}
        override fun onTransferEnd(source: DataSource, dataSpec: DataSpec, isNetwork: Boolean) {}
    }

    // What ExoPlayer reports

    private fun find(item: ItemId) = entries.firstOrNull()?.takeIf { it.item.id == item }
    private fun started() = entries.firstOrNull()?.takeIf { it.hasStarted }

    /** Tells the core how the present state of ExoPlayer differs from what it was told before. */
    private fun follow() {
        val playing = exo.currentMediaItem?.mediaId
        // ExoPlayer reports once more while it is released.
        if (playing == null || entries.isEmpty()) return
        while (entries.first().item.id.toString() != playing) {
            val last = entries.removeAt(0)
            passed = last.item.id
            last.end(End.FINISHED)
            exo.removeMediaItem(0)
            writeVolume()
        }
        val entry = entries.first()
        when (exo.playbackState) {
            Player.STATE_BUFFERING -> {}
            Player.STATE_READY -> ready(entry)
            // It does not go on by itself to an item that came as this one ended.
            Player.STATE_ENDED -> if (entries.size > 1) exo.seekTo(1, 0) else entry.end(End.FINISHED)
            Player.STATE_IDLE -> exo.playerError?.let { entry.end(endOf(it)) }
        }
        if (entry.hasStarted) {
            reportWaiting(entry)
            reportDuration(entry)
        }
    }

    private fun ready(entry: Entry) {
        if (!entry.hasStarted) {
            if (cannotBeginAt(entry.item.start, entry)) return giveUp(entry)
            entry.hasStarted = true
            if (isBroadcast()) entry.originMillis = placeMillis()
            entry.reports.started()
            outputRate?.let(entry.reports::sampleRate)
        }
        if (!entry.isSettled) {
            entry.isSettled = true
            entry.reports.settled()
        }
    }

    private fun Entry.end(end: End) {
        if (isOver) return
        isOver = true
        reports.ended(end)
    }

    /** After a jump to sound that is there already, ExoPlayer is in the same state for a moment, but waits for nothing. */
    private fun reportWaiting(entry: Entry) {
        val waits = exo.playbackState == Player.STATE_BUFFERING && (entry.waits || exo.totalBufferedDuration == 0L)
        if (waits == entry.waits) return
        entry.waits = waits
        entry.reports.waiting(waits)
    }

    private fun reportDuration(entry: Entry) {
        val millis = exo.duration
        if (millis == C.TIME_UNSET || millis == entry.durationMillis || isBroadcast()) return
        entry.durationMillis = millis
        entry.reports.duration(millis / 1000.0)
    }

    private fun secondsOf(entry: Entry) = (placeMillis() - entry.originMillis) / 1000.0

    /** The window of a broadcast moves along with it, so the position in it hardly changes. */
    private fun placeMillis() = exo.currentPosition + (window()?.positionInFirstPeriodMs ?: 0)
    private fun isBroadcast() = window()?.run { isLive && isDynamic } ?: false
    private fun window() = windowOf(exo.currentTimeline, exo.currentMediaItemIndex)
    private fun windowOf(timeline: Timeline, index: Int) = timeline.takeUnless { it.isEmpty }?.getWindow(index, Timeline.Window())

    private companion object {
        const val POSITION_EVERY_MILLIS = 250L
        const val ARRIVALS_EVERY_MILLIS = 1000L
        val MUSIC: AudioAttributes = AudioAttributes.Builder().setUsage(C.USAGE_MEDIA).setContentType(C.AUDIO_CONTENT_TYPE_MUSIC).build()
    }
}

internal fun millisOf(seconds: Double) = (seconds * 1000).roundToLong()

internal fun endOf(error: PlaybackException) = if (error.cause is AudioSink.InitializationException) End.NO_OUTPUT else End.FAILED

private class Renderers(context: Context, private val sound: SoundStages?) : DefaultRenderersFactory(context) {
    override fun buildAudioSink(context: Context, enableFloatOutput: Boolean, enableAudioOutputPlaybackParams: Boolean): AudioSink =
        MusicSink(DefaultAudioSink.Builder(context).setAudioProcessors(listOfNotNull(sound?.processor).toTypedArray()).build())
}

/**
 * Connects again when a connection breaks, which bridges a change of the network. An address that the server refuses is
 * the core's affair, because it can ask for another one.
 */
internal object Retries : DefaultLoadErrorHandlingPolicy() {
    override fun getRetryDelayMsFor(loadErrorInfo: LoadErrorInfo) =
        if (loadErrorInfo.exception is InvalidResponseCodeException) C.TIME_UNSET else super.getRetryDelayMsFor(loadErrorInfo)
}
