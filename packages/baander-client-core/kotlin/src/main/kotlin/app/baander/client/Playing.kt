package app.baander.client

import kotlinx.serialization.Serializable
import java.nio.ByteBuffer

typealias ItemId = Long
typealias BufferId = Long

/**
 * The app's player. It plays the items the core names; which item, when and how loud is the core's decision.
 *
 * One item is the current one, the others follow it or play beside it. A command for an item that is neither
 * open nor waiting does nothing. The core calls a function of an ability only when [abilities] has it, so a
 * player without that ability leaves the function out.
 */
interface MediaPlaying {
    /** Read once, when the client begins. */
    val abilities: Set<PlayerAbility> get() = emptySet()

    /**
     * Gets ready for a video whose media is not known yet. It throws a [ServiceException] when this player cannot
     * play at all, so that the server is not asked for anything.
     */
    fun prepare() {}

    /** Makes this the current item, in place of every other one. It throws a [ServiceException] when this player cannot play at all. */
    fun open(item: PlayerItem, paused: Boolean, events: PlayerEvents)

    /**
     * Puts the item behind all others; false when that failed. Until [setSound] the player may give it the processing
     * of the item before it. For [PlayerAbility.FOLLOWING_ITEMS].
     */
    fun append(item: PlayerItem, events: PlayerEvents): Boolean = false

    /** Removes the items that have not become the current one. For [PlayerAbility.FOLLOWING_ITEMS]. */
    fun dropFollowing() {}

    /**
     * Plays the item at once while the current one goes on; false when that failed. It becomes the current one when
     * that is closed. For [PlayerAbility.SECOND_ITEM].
     */
    fun openBeside(item: PlayerItem, events: PlayerEvents): Boolean = false

    /** Ends the current item with those that follow it, or the one beside it. */
    fun close(item: ItemId)

    fun setPaused(item: ItemId, paused: Boolean)
    fun seek(item: ItemId, seconds: Double)

    /** The position now, more recent than the last event; seconds. */
    fun position(item: ItemId): Double

    /** The loudness of the item from 0 to 1 below the player's volume. */
    fun setLevel(item: ItemId, level: Double)

    /** For [PlayerAbility.PROCESSING]. */
    fun setSound(item: ItemId, sound: List<SoundStage>) {}

    /** Plays the sound this much later than the picture; negative for earlier. For [PlayerAbility.AUDIO_DELAY]. */
    fun setAudioDelay(item: ItemId, seconds: Double) {}

    /**
     * Plays this stream of the file, or shows no subtitles. A player that does not know FFmpeg's indexes finds it by the
     * rest of the choice. False when the file has no such stream, when more than one could be meant, or when the player
     * has not read the streams yet. Once [PlayerEvents.contents] has named tracks of the item, a sound or a subtitle of
     * pictures that gets false comes from the server, in a stream that the core opens in place of the file. For
     * [PlayerAbility.TRACK_SELECTION], and of subtitles for [PlayerAbility.SUBTITLES].
     */
    fun selectTrack(item: ItemId, track: TrackChoice): Boolean = false

    /** Shows this subtitle in place of any other; false when that failed. For [PlayerAbility.SUBTITLES]. */
    fun showSubtitleFile(item: ItemId, file: SubtitleFile): Boolean = false

    /** Takes the file of [showSubtitleFile] away, if there is one. For [PlayerAbility.SUBTITLES]. */
    fun hideSubtitleFile(item: ItemId) {}

    /**
     * Shows every subtitle of the item this much later; negative for earlier. For a stream that begins inside the video
     * this is that far negative, because a subtitle file counts from the beginning of the video. For
     * [PlayerAbility.SUBTITLES].
     */
    fun setSubtitleDelay(item: ItemId, seconds: Double) {}

    /**
     * Whether the samples of the item reach the output as they were decoded; false while that is unknown. For
     * [PlayerAbility.EXCLUSIVE_OUTPUT].
     */
    fun isExact(item: ItemId): Boolean = false

    // These hold for every item, also for later ones. They start at 1, false and 1.
    fun setVolume(volume: Double)
    fun setMuted(muted: Boolean)

    /** The pitch stays. */
    fun setSpeed(speed: Double)

    /**
     * Takes the output for this app alone, so that the system changes no sample. It is shared at first. For
     * [PlayerAbility.EXCLUSIVE_OUTPUT].
     */
    fun setExclusive(exclusive: Boolean) {}

    /** An empty name is the system's own choice, as at first. For [PlayerAbility.OUTPUTS]. */
    fun setOutput(name: String) {}

    /** Reports all outputs there are soon, and again whenever they change. For [PlayerAbility.OUTPUTS]. */
    fun followOutputs(report: (List<AudioOutput>) -> Unit) {}

    /**
     * The next bytes of a buffer, which is new when nothing was added to it before. It throws a [ServiceException] when
     * it cannot keep them, for example on a full disk.
     */
    fun add(bytes: ByteBuffer, buffer: BufferId)

    /** Takes all bytes out of the buffer, because the media arrives from its beginning again. */
    fun empty(buffer: BufferId)

    /** No more bytes come: the buffer is whole, or its items fail where it ends. */
    fun end(buffer: BufferId, whole: Boolean)

    /** Frees the buffer. An item that still reads it fails. */
    fun drop(buffer: BufferId)
}

/** What a player does beyond the functions that every player has. */
enum class PlayerAbility(internal val bit: Int) {
    /** Without it the next item is opened after the end of the one before it. */
    FOLLOWING_ITEMS(1),

    /** The first sample of a following item comes right after the last one before it. */
    GAPLESS(2),
    SECOND_ITEM(4),

    /** The `sound` of an item and [MediaPlaying.setSound]. */
    PROCESSING(8),
    EXCLUSIVE_OUTPUT(16),
    AUDIO_DELAY(32),
    OUTPUTS(64),

    /** The app can measure the sound while the player processes it, for a screen that draws it. */
    ANALYSIS(128),

    /** Of picture and sound. Without it the server makes a stream with the chosen ones. */
    TRACK_SELECTION(256),

    /** Without it the server draws the subtitle into the picture. */
    SUBTITLES(512),

    /**
     * With [SUBTITLES]: the player draws `ass` files with their styles and fonts, and it reads the texts inside the file of
     * a video. Without it [MediaPlaying.showSubtitleFile] gets every text as `vtt`, and the server draws ASS and SSA from
     * inside the file into the picture. Subtitles that are pictures come from the file in both cases.
     */
    STYLED_SUBTITLES(1024),
}

data class PlayerItem(
    /** The core uses no number twice. */
    val id: ItemId,
    val source: Source,
    /** Where the item begins, in seconds. A buffer has no position before the whole of it has arrived. */
    val start: Double,
    /** Its loudness from 0 to 1 below the player's volume. */
    val level: Double,
    /** The processing of its sound, in order. A player that can do none ignores it. */
    val sound: List<SoundStage>,
    /** The pictures of a video in a second, for a screen that can show each one equally long. */
    val frameRate: Double?,
    /** It starts again at its end, so that only a failure ends it. */
    val loops: Boolean,
    /** It shows its last picture after its end, where [MediaPlaying.seek] and [MediaPlaying.setPaused] go on with it. */
    val staysAtEnd: Boolean,
    /** It is a video, and neither music nor radio. */
    val isVideo: Boolean,
) {
    sealed interface Source {
        /** The address may be signed, so it goes into no log. */
        data class Address(val url: String) : Source

        /** Media that the core requests for the player. */
        data class Buffer(val id: BufferId) : Source
    }
}

/** One step of the processing between a decoder and the output. */
sealed interface SoundStage {
    /** Multiplies every sample. */
    data class Gain(val factor: Double) : SoundStage

    /** A second-order filter with a0 = 1, in the formulas of the Audio EQ Cookbook. */
    data class Biquad(val b0: Double, val b1: Double, val b2: Double, val a1: Double, val a2: Double) : SoundStage

    /** Works on the RMS level of the average of the channels, in decibels and milliseconds. */
    data class Compressor(val threshold: Double, val ratio: Double, val knee: Double, val attack: Double, val release: Double) : SoundStage

    /** Each stereo channel is made of [direct] times itself and [cross] times the other one. */
    data class ChannelMatrix(val direct: Double, val cross: Double) : SoundStage

    /** No sample passes the limit, full scale being 1. */
    data class Limiter(val limit: Double) : SoundStage

    companion object {
        /** From a kind and five values for each stage. */
        internal fun listOf(numbers: DoubleArray): List<SoundStage> = numbers.toList().chunked(6) { stage ->
            when (stage[0].toInt()) {
                1 -> Gain(stage[1])
                2 -> Biquad(stage[1], stage[2], stage[3], stage[4], stage[5])
                3 -> Compressor(stage[1], stage[2], stage[3], stage[4], stage[5])
                4 -> ChannelMatrix(stage[1], stage[2])
                5 -> Limiter(stage[1])
                else -> error("The client core has a new kind of sound stage.")
            }
        }

        /** The same numbers for these stages. */
        internal fun numbersOf(sound: List<SoundStage>): DoubleArray = sound.flatMap { stage ->
            when (stage) {
                is Gain -> listOf(1.0, stage.factor)
                is Biquad -> listOf(2.0, stage.b0, stage.b1, stage.b2, stage.a1, stage.a2)
                is Compressor -> listOf(3.0, stage.threshold, stage.ratio, stage.knee, stage.attack, stage.release)
                is ChannelMatrix -> listOf(4.0, stage.direct, stage.cross)
                is Limiter -> listOf(5.0, stage.limit)
            }.let { numbers -> numbers + List(6 - numbers.size) { 0.0 } }
        }.toDoubleArray()
    }
}

/** In the order of the C interface. */
enum class TrackKind { VIDEO, AUDIO, SUBTITLE }

/** The stream that an item is to play, with what tells it from the others of its kind in the file. */
data class TrackChoice(
    val kind: TrackKind,
    /** Its FFmpeg index in the file. Null for no subtitles. */
    val stream: Int?,
    /** How many streams of its kind come before it in the file. Tracks that the player cannot read count too. */
    val place: Int,
    /** How many streams of its kind there are. With 0 nothing but the index is known, as of a stream of pictures. */
    val count: Int,
    /** In FFmpeg's names. */
    val codec: String,
    /** As the server lists it: `eng` or `en`, and `und` or nothing when the file does not say. */
    val language: String,
    /** The channels of a sound, 0 when unknown. */
    val channels: Int,
)

/** A subtitle that is no part of the video's file, with the name and the fonts to show it with. */
class SubtitleFile(val bytes: ByteArray, val format: Format, val title: String, val language: String, val fonts: List<SubtitleFont>) {
    enum class Format { VTT, ASS }
}

class SubtitleFont(
    /** The server's name for it, which may be used as a file name. */
    val key: String,
    val bytes: ByteArray,
    val mimeType: String,
)

data class AudioOutput(
    /** The player's name for it, which stays the same; empty for the system's own choice. */
    val name: String,
    /** What a person reads. */
    val label: String,
)

/** A stream that the player found in the file of an item. */
data class MediaTrack(
    val kind: TrackKind,
    /** Its FFmpeg index in the file. Null when the player does not know it. */
    val stream: Int?,
    val language: String = "",
    val title: String = "",
    val codec: String = "",
    /** 0 when unknown. */
    val channels: Int = 0,
    val isDefault: Boolean = false,
    val isCommentary: Boolean = false,
    val isForced: Boolean = false,
    /** For people who do not hear the sound. */
    val isSdh: Boolean = false,
    /** A subtitle that is a series of pictures. */
    val hasPictures: Boolean = false,
    /** The audio track that plays. */
    val plays: Boolean = false,
) {
    internal val flags: Int
        get() = listOf(isDefault, isCommentary, isForced, isSdh, hasPictures, plays)
            .foldIndexed(0) { place, sum, isSet -> if (isSet) sum or (1 shl place) else sum }
}

/** Times are in seconds. */
data class Chapter(val start: Double, val end: Double, val title: String)

/**
 * Takes what the player reports about one item, from any thread. It does nothing any more once the client has ended.
 */
class PlayerEvents internal constructor(private val core: Core, private val item: ItemId, private val buffer: BufferId?) {
    enum class End(internal val code: Int) {
        /** The media ended, wherever its duration says that it does. */
        FINISHED(0),
        FAILED(1),

        /** No sound output could be opened, so another version of the media would not sound either. */
        NO_OUTPUT(2),

        /** The file names no places, so the player cannot begin or go on in the middle of it. From its beginning it plays. */
        NO_PLACES(3),
    }

    /** The item is open and plays, or stands at its start when paused. A following item has become the current one. */
    fun started() = report(1)

    /** The item goes on, or stands at its new position when paused, after it was opened or moved. */
    fun settled() = report(2)

    /**
     * Nothing more comes of the item, unless it stays at its end and is moved. Neither [MediaPlaying.close] nor an item
     * in its place makes this event.
     */
    fun ended(end: End) = report(3, end.code.toDouble())

    /** Some times a second while the item plays. */
    fun position(seconds: Double) = report(4, seconds)

    /** The media's own duration. It can change while the media arrives. */
    fun duration(seconds: Double) = report(5, seconds)

    /** Samples per second. */
    fun sampleRate(rate: Int) = report(6, rate.toDouble())

    /** The system or a key of the device paused the item or let it go on. The core's command makes no event. */
    fun paused(paused: Boolean) = report(7, paused)

    /** Whether the item waits for data. */
    fun waiting(waiting: Boolean) = report(8, waiting)

    /** [MediaPlaying.isExact] may have another answer. */
    fun exactnessChanged() = report(9)

    /** The item is in memory up to here; 0 when that is unknown. */
    fun buffered(seconds: Double) = report(13, seconds)

    /** The pictures in a second, as they were found in the file. */
    fun frameRate(rate: Double) = report(14, rate)

    /** Whether the screen shows the picture in high dynamic range. */
    fun highDynamicRange(shown: Boolean) = report(15, shown)

    /** Whether the sound output decodes the sound itself. */
    fun passthrough(used: Boolean) = report(16, used)

    /**
     * Bytes of the item arrive. A player that can tell says so, at most once a second, while the item opens or waits.
     * Without it an item that brings no sound for ten seconds counts as interrupted, and is opened again.
     */
    fun loading() = report(17)

    /** The item needs the bytes of its buffer, once for each buffer. */
    fun needsBuffer() {
        if (buffer != null) core.report(Core.BUFFER_WANTED, buffer)
    }

    /** All tracks and chapters of the item's file, again whenever they change. No tracks mean that they are not read yet. */
    fun contents(tracks: List<MediaTrack>, chapters: List<Chapter> = emptyList()) = core.onClient { client ->
        Native.playerContents(
            client,
            item,
            tracks.flatMap { listOf(it.kind.ordinal, it.stream ?: -1, it.channels, it.flags) }.toIntArray(),
            utf8(tracks.flatMap { listOf(it.language, it.title, it.codec) }),
            chapters.flatMap { listOf(it.start, it.end) }.toDoubleArray(),
            utf8(chapters.map { it.title }),
        )
    }

    /** The event is the number of a BAANDER_ITEM_* in baander_client.h. */
    private fun report(event: Int, value: Double = 0.0) = core.report(event, item, value)
    private fun report(event: Int, value: Boolean) = report(event, if (value) 1.0 else 0.0)
}

/** What a player plays, in FFmpeg's names. The server picks a version of the media by it. */
@Serializable
data class PlayableMedia(
    val containers: List<String>,
    val audioCodecs: List<String>,
    /** `file`, `hls` or `dash`. */
    val transports: List<String>,
    val videoCodecs: List<String> = emptyList(),
    /** What the sound output decodes itself. */
    val passthroughAudioCodecs: List<String> = emptyList(),
    val pixelFormats: List<String> = emptyList(),
    val maxWidth: Int? = null,
    val maxHeight: Int? = null,
    val maxAudioChannels: Int? = null,
    val maxBitDepth: Int = 8,
    val supportsHdr: Boolean = false,
)
