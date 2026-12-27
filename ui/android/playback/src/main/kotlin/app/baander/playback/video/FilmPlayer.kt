package app.baander.playback.video

import android.content.Context
import android.content.pm.PackageManager
import android.net.Uri
import android.os.Build
import android.os.Handler
import android.os.Looper
import android.view.Surface
import androidx.media3.common.AudioAttributes
import androidx.media3.common.C
import androidx.media3.common.ColorInfo
import androidx.media3.common.Format
import androidx.media3.common.MediaItem
import androidx.media3.common.PlaybackParameters
import androidx.media3.common.Player
import androidx.media3.common.Timeline
import androidx.media3.common.TrackSelectionOverride
import androidx.media3.common.TrackSelectionParameters
import androidx.media3.common.Tracks
import androidx.media3.common.VideoSize
import androidx.media3.common.text.CueGroup
import androidx.media3.common.util.Util
import androidx.media3.datasource.DataSource
import androidx.media3.datasource.okhttp.OkHttpDataSource
import androidx.media3.exoplayer.DecoderReuseEvaluation
import androidx.media3.exoplayer.DefaultRenderersFactory
import androidx.media3.exoplayer.ExoPlayer
import androidx.media3.exoplayer.analytics.AnalyticsListener
import androidx.media3.exoplayer.audio.AudioSink
import androidx.media3.exoplayer.hls.HlsMediaSource
import androidx.media3.exoplayer.mediacodec.MediaCodecSelector
import androidx.media3.exoplayer.mediacodec.MediaCodecUtil
import androidx.media3.exoplayer.source.MediaSource
import androidx.media3.exoplayer.source.ProgressiveMediaSource
import app.baander.client.ItemId
import app.baander.client.PlayerEvents.End
import app.baander.client.PlayerItem
import app.baander.client.PlayerItem.Source
import app.baander.client.ServiceException
import app.baander.client.SubtitleFile
import app.baander.client.TrackChoice
import app.baander.client.TrackKind
import app.baander.playback.FilmReports
import app.baander.playback.Retries
import app.baander.playback.endOf
import kotlin.math.ceil
import kotlin.math.roundToLong
import okhttp3.Call

internal val FILM_SOUND: AudioAttributes = AudioAttributes.Builder().setUsage(C.USAGE_MEDIA).setContentType(C.AUDIO_CONTENT_TYPE_MOVIE).build()

/**
 * The part of [app.baander.playback.Media3Player] for films and episodes, on the same [looper]. It has an ExoPlayer of
 * its own, whose sound may reach a receiver as it is in the file, and which holds the decoders only while a film is open.
 */
internal class FilmPlayer(private val context: Context, private val looper: Looper, http: Call.Factory) {
    private class Entry(val item: PlayerItem, val isStream: Boolean, val reports: FilmReports) {
        var level = item.level
        var hasStarted = false
        var isSettled = false
        var isOver = false
        var waits = false
        var durationMillis = C.TIME_UNSET
        var bufferedMillis = 0L

        /** The texts of a subtitle file, and how much later than the file says they are shown. */
        var texts: SubtitleTexts? = null
        var delayMillis = 0L
    }

    private val handler = Handler(looper)
    val film = Film(handler)

    private val network = DataSource.Factory { PatientSource(OkHttpDataSource.Factory(http).createDataSource()) }
    private val isTv = context.packageManager.hasSystemFeature(PackageManager.FEATURE_LEANBACK)
    private var entry: Entry? = null
    private var volume = 1.0
    private var isMuted = false
    private var speed = 1.0
    internal var exo: ExoPlayer? = null
        private set

    /** The pictures in a second of the film that a TV is to follow, 0 when unknown. */
    private var followedRate = 0f

    init {
        film.onSurfaceChange = {
            exo?.setVideoSurface(film.surface)
            followRate(followedRate)
        }
    }

    private val tick = object : Runnable {
        override fun run() {
            val exo = exo ?: return
            if (!exo.isPlaying) return
            entry?.takeIf { it.hasStarted }?.run {
                reports.position(exo.currentPosition / 1000.0)
                reportBuffered(this, exo.bufferedPosition)
            }
            handler.postDelayed(this, POSITION_EVERY_MILLIS)
        }
    }
    private val changeTexts = Runnable(::showTexts)

    private fun newPlayer(): ExoPlayer = ExoPlayer.Builder(context, DefaultRenderersFactory(context).setEnableDecoderFallback(true))
        .setLooper(looper)
        .setAudioAttributes(FILM_SOUND, /* handleAudioFocus = */ false)
        // Android may pass on to its maker what it is told of each film.
        .setUsePlatformDiagnostics(false)
        .build()
        .also { exo ->
            exo.addListener(Follower())
            exo.addAnalyticsListener(Listener())
            exo.setVideoSurface(film.surface)
            exo.playbackParameters = PlaybackParameters(speed.toFloat())
        }

    // What the core orders

    fun plays(item: ItemId) = entry?.item?.id == item

    fun open(item: PlayerItem, paused: Boolean, reports: FilmReports) {
        val address = (item.source as? Source.Address)?.url ?: throw ServiceException("A film plays only from an address.")
        val uri = Uri.parse(address)
        val isStream = Util.inferContentType(uri) == C.CONTENT_TYPE_HLS
        val media = MediaItem.Builder().setMediaId(item.id.toString()).setUri(uri).build()
        val exo = exo ?: newPlayer().also { this.exo = it }
        entry = Entry(item, isStream, reports)
        film.cues.value = emptyList()
        // A subtitle that the file marks for everybody is shown only when the core chooses it.
        exo.trackSelectionParameters = TrackSelectionParameters.Builder().setTrackTypeDisabled(C.TRACK_TYPE_TEXT, true).build()
        exo.playWhenReady = !paused
        exo.setMediaSource(sources(isStream).setLoadErrorHandlingPolicy(Retries).createMediaSource(media), millisOf(item.start))
        writeVolume()
        exo.prepare()
    }

    private fun sources(isStream: Boolean): MediaSource.Factory =
        if (isStream) HlsMediaSource.Factory(network) else ProgressiveMediaSource.Factory(network, FilmExtractors())

    fun close() {
        entry = null
        film.cues.value = emptyList()
        film.isDrawn.value = false
        followRate(0f)
        handler.removeCallbacks(tick)
        handler.removeCallbacks(changeTexts)
        exo?.release()
        exo = null
    }

    fun setPaused(paused: Boolean) {
        exo?.playWhenReady = !paused
    }

    fun seek(seconds: Double) {
        val entry = entry ?: return
        entry.isSettled = false
        entry.isOver = false
        exo?.seekTo(millisOf(seconds))
    }

    fun position(): Double = (exo?.currentPosition ?: 0) / 1000.0

    fun setLevel(level: Double) {
        entry?.level = level
        writeVolume()
    }

    fun setVolume(volume: Double) {
        this.volume = volume
        writeVolume()
    }

    fun setMuted(muted: Boolean) {
        isMuted = muted
        writeVolume()
    }

    private fun writeVolume() {
        exo?.volume = if (isMuted) 0f else (volume * (entry?.level ?: 1.0)).toFloat()
    }

    fun setSpeed(speed: Double) {
        this.speed = speed
        exo?.playbackParameters = PlaybackParameters(speed.toFloat())
    }

    // Tracks and subtitles

    fun selectTrack(choice: TrackChoice): Boolean {
        val exo = exo ?: return false
        val type = choice.kind.type
        if (choice.stream == null) {
            if (choice.kind == TrackKind.SUBTITLE) exo.changeSelection { setTrackTypeDisabled(type, true) }
            return choice.kind == TrackKind.SUBTITLE
        }
        val tracks = exo.currentTracks.of(choice.kind)
        val track = tracks.getOrNull(placeOf(choice, tracks.map { it.format }) ?: return false) ?: return false
        if (!track.isTrackSupported(0, /* allowExceedsCapabilities = */ true)) return false
        exo.select(track)
        return true
    }

    private fun ExoPlayer.select(track: Tracks.Group) = changeSelection {
        setOverrideForType(TrackSelectionOverride(track.mediaTrackGroup, 0)).setTrackTypeDisabled(track.type, false)
    }

    private inline fun ExoPlayer.changeSelection(change: TrackSelectionParameters.Builder.() -> Unit) {
        trackSelectionParameters = trackSelectionParameters.buildUpon().apply(change).build()
    }

    fun showSubtitleFile(file: SubtitleFile): Boolean {
        val entry = entry ?: return false
        if (file.format != SubtitleFile.Format.VTT) return false
        entry.texts = SubtitleTexts.of(file.bytes) ?: return false
        showTexts()
        return true
    }

    fun hideSubtitleFile() {
        if (entry?.texts == null) return
        entry?.texts = null
        handler.removeCallbacks(changeTexts)
        film.cues.value = emptyList()
    }

    /** Only the texts of a subtitle file can wait. Pictures arrive from ExoPlayer when they are due. */
    fun setSubtitleDelay(seconds: Double) {
        entry?.delayMillis = millisOf(seconds)
        showTexts()
    }

    private fun showTexts() {
        handler.removeCallbacks(changeTexts)
        val entry = entry ?: return
        val texts = entry.texts ?: return
        val exo = exo ?: return
        val now = Util.msToUs(exo.currentPosition - entry.delayMillis)
        film.cues.value = texts.at(now)
        val next = texts.changeAfter(now)?.takeIf { exo.isPlaying } ?: return
        handler.postDelayed(changeTexts, ceil((next - now) / 1000 / speed).toLong())
    }

    // What ExoPlayer reports

    private inner class Follower : Player.Listener {
        override fun onEvents(player: Player, events: Player.Events) {
            // ExoPlayer reports once more while it is released.
            val entry = entry ?: return
            if (events.contains(Player.EVENT_TRACKS_CHANGED)) readTracks(entry, player.currentTracks)
            if (events.contains(Player.EVENT_IS_PLAYING_CHANGED)) {
                handler.removeCallbacks(tick)
                tick.run()
            }
            follow(entry, player)
            if (events.containsAny(Player.EVENT_IS_PLAYING_CHANGED, Player.EVENT_POSITION_DISCONTINUITY, Player.EVENT_PLAYBACK_PARAMETERS_CHANGED)) showTexts()
        }

        override fun onCues(cueGroup: CueGroup) {
            if (entry?.texts == null) film.cues.value = cueGroup.cues
        }

        override fun onVideoSizeChanged(videoSize: VideoSize) {
            if (videoSize.height > 0) film.mutableShape.value = videoSize.width * videoSize.pixelWidthHeightRatio / videoSize.height
        }

        override fun onRenderedFirstFrame() {
            film.isDrawn.value = true
        }
    }

    private inner class Listener : AnalyticsListener {
        override fun onVideoInputFormatChanged(eventTime: AnalyticsListener.EventTime, format: Format, decoderReuseEvaluation: DecoderReuseEvaluation?) {
            val entry = entryOf(eventTime) ?: return
            val rate = entry.item.frameRate ?: format.frameRate.toDouble()
            if (rate > 0) {
                entry.reports.frameRate(rate)
                // The server's stream of the same film does not name it, and another change would darken the screen again.
                followRate(rate.toFloat())
            }
            entry.reports.highDynamicRange(ColorInfo.isTransferHdr(format.colorInfo) && showsHdr(context))
        }

        override fun onAudioTrackInitialized(eventTime: AnalyticsListener.EventTime, audioTrackConfig: AudioSink.AudioTrackConfig) {
            entryOf(eventTime)?.reports?.passthrough(!Util.isEncodingLinearPcm(audioTrackConfig.encoding))
        }
    }

    /** News of the film before can still come after its successor was opened. */
    private fun entryOf(event: AnalyticsListener.EventTime): Entry? {
        if (event.timeline.isEmpty) return null
        val media = event.timeline.getWindow(event.windowIndex, Timeline.Window()).mediaItem.mediaId
        return entry?.takeIf { it.item.id.toString() == media }
    }

    /**
     * Has the TV show as many pictures in a second as the film, or a multiple. Android does it as far as the person
     * allows in its settings. ExoPlayer itself only asks for changes that nobody sees, as is right for a phone.
     */
    private fun followRate(rate: Float) {
        if (!isTv || Build.VERSION.SDK_INT < 31) return
        followedRate = rate
        val isKnown = rate > 0
        exo?.videoChangeFrameRateStrategy =
            if (isKnown) C.VIDEO_CHANGE_FRAME_RATE_STRATEGY_OFF else C.VIDEO_CHANGE_FRAME_RATE_STRATEGY_ONLY_IF_SEAMLESS
        val surface = film.surface?.takeIf { it.isValid } ?: return
        if (isKnown) surface.setFrameRate(rate, Surface.FRAME_RATE_COMPATIBILITY_FIXED_SOURCE, Surface.CHANGE_FRAME_RATE_ALWAYS)
        else surface.setFrameRate(0f, Surface.FRAME_RATE_COMPATIBILITY_DEFAULT, Surface.CHANGE_FRAME_RATE_ONLY_IF_SEAMLESS)
    }

    private fun readTracks(entry: Entry, tracks: Tracks) {
        if (tracks.isEmpty) return
        val exo = exo ?: return
        // What the server made of the film is made for this device.
        val isTooMuch = !entry.isStream && tracks.of(TrackKind.VIDEO).run { isNotEmpty() && none { decodes(it.format) } }
        if (isTooMuch) return fail(entry)
        val sounds = tracks.of(TrackKind.AUDIO)
        // ExoPlayer would prefer a sound in the language of the device.
        if (sounds.size > 1 && exo.trackSelectionParameters.overrides.keys.none { it.type == C.TRACK_TYPE_AUDIO }) {
            exo.select(sounds[defaultPlace(sounds.map { it.format })])
        }
        entry.reports.contents(tracks.described())
    }

    private fun decodes(format: Format): Boolean = try {
        MediaCodecUtil.getDecoderInfosSoftMatch(MediaCodecSelector.DEFAULT, format, /* secure = */ false, /* tunneling = */ false).any {
            it.isFormatFunctionallySupported(context, format) &&
                (format.width <= 0 || it.isVideoSizeAndRateSupported(format.width, format.height, format.frameRate.toDouble()))
        }
    } catch (_: MediaCodecUtil.DecoderQueryException) {
        false
    }

    private fun fail(entry: Entry) {
        exo?.stop()
        entry.end(End.FAILED)
    }

    private fun follow(entry: Entry, player: Player) {
        when (player.playbackState) {
            Player.STATE_READY -> ready(entry, player.currentTracks)
            Player.STATE_ENDED -> entry.end(End.FINISHED)
            Player.STATE_IDLE -> exo?.playerError?.let { entry.end(endOf(it)) }
        }
        if (!entry.hasStarted) return
        reportWaiting(entry, player)
        reportDuration(entry, player)
    }

    private fun ready(entry: Entry, tracks: Tracks) {
        if (entry.isOver) return
        if (!entry.hasStarted) {
            // ExoPlayer leaves out a picture or a sound that nothing here can decode, and plays the rest.
            if (listOf(C.TRACK_TYPE_VIDEO, C.TRACK_TYPE_AUDIO).any { tracks.containsType(it) && !tracks.isTypeSelected(it) }) return fail(entry)
            entry.hasStarted = true
            entry.reports.started()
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

    private fun reportWaiting(entry: Entry, player: Player) {
        val waits = player.playbackState == Player.STATE_BUFFERING
        if (waits == entry.waits) return
        entry.waits = waits
        entry.reports.waiting(waits)
    }

    /** A stream grows while the server makes it, and the core knows how long the film is. */
    private fun reportDuration(entry: Entry, player: Player) {
        val millis = player.duration
        if (millis == C.TIME_UNSET || millis == entry.durationMillis || player.isCurrentMediaItemDynamic) return
        entry.durationMillis = millis
        entry.reports.duration(millis / 1000.0)
    }

    private fun reportBuffered(entry: Entry, millis: Long) {
        if (millis == entry.bufferedMillis) return
        entry.bufferedMillis = millis
        entry.reports.buffered(millis / 1000.0)
    }

    private companion object {
        const val POSITION_EVERY_MILLIS = 250L

        fun millisOf(seconds: Double) = (seconds * 1000).roundToLong()
    }
}
