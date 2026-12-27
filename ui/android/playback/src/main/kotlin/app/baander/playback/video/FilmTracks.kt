package app.baander.playback.video

import androidx.media3.common.C
import androidx.media3.common.Format
import androidx.media3.common.MimeTypes
import androidx.media3.common.Tracks
import androidx.media3.common.util.Util
import app.baander.client.MediaTrack
import app.baander.client.TrackChoice
import app.baander.client.TrackKind
import app.baander.playback.CODECS

/** ExoPlayer's names for the kinds that it plays, with the core's. */
private val KINDS = mapOf(C.TRACK_TYPE_VIDEO to TrackKind.VIDEO, C.TRACK_TYPE_AUDIO to TrackKind.AUDIO, C.TRACK_TYPE_TEXT to TrackKind.SUBTITLE)

internal val TrackKind.type get() = KINDS.entries.first { it.value == this }.key

/** Android's names of subtitles that are pictures, with FFmpeg's. */
private val PICTURES = mapOf(
    MimeTypes.APPLICATION_PGS to "hdmv_pgs_subtitle",
    MimeTypes.APPLICATION_VOBSUB to "dvd_subtitle",
    MimeTypes.APPLICATION_DVBSUBS to "dvb_subtitle",
)

private val NAMES = CODECS + VIDEO_CODECS + PICTURES + mapOf(
    MimeTypes.APPLICATION_SUBRIP to "subrip",
    MimeTypes.APPLICATION_TX3G to "mov_text",
    MimeTypes.TEXT_SSA to "ass",
    MimeTypes.TEXT_VTT to "webvtt",
    MimeTypes.AUDIO_E_AC3_JOC to "eac3",
    MimeTypes.AUDIO_DTS_HD to "dts",
    MimeTypes.AUDIO_DTS_EXPRESS to "dts",
    MimeTypes.AUDIO_TRUEHD to "truehd",
)

/** ExoPlayer turns subtitles into cues while it reads the file, and moves the name of their codec. */
private val Format.media: String? get() = if (sampleMimeType == MimeTypes.APPLICATION_MEDIA3_CUES) codecs else sampleMimeType

/** Null for one that has no single name in FFmpeg. */
private val Format.codec: String? get() = NAMES[media]

/** `eng`, `en` and `en-GB` are the same here. Null when the file does not say. */
private fun language(code: String?): String? =
    code?.let(Util::normalizeLanguageCode)?.substringBefore('-')?.takeUnless { it.isEmpty() || it == C.LANGUAGE_UNDETERMINED }

/** Whether both could be the same. What one side does not know speaks against nothing. */
private fun <Fact> agree(one: Fact?, other: Fact?) = one == null || other == null || one == other

/**
 * The place of the track that is meant among [tracks], which are those of its kind in the order of the file; null when
 * that could be none or more than one.
 *
 * ExoPlayer leaves out the tracks that it cannot read. So the place in the file is certain only when none is missing,
 * and otherwise tells how far a track can have moved up.
 */
internal fun placeOf(choice: TrackChoice, tracks: List<Format>): Int? {
    val missing = choice.count - tracks.size
    val isCounted = choice.count > 0 && missing >= 0
    return tracks.indices.filter { place ->
        val track = tracks[place]
        val isThere = !isCounted || choice.place - place in 0..missing
        val isAlike = agree(track.codec, choice.codec.ifEmpty { null })
        val isSame = agree(language(track.language), language(choice.language)) &&
            agree(track.channelCount.takeIf { it > 0 }, choice.channels.takeIf { it > 0 })
        isThere && isAlike && (isSame || (isCounted && missing == 0))
    }.singleOrNull()
}

/** What plays when nobody chooses a sound: the server takes the first one that the file marks as default, or the first of all. */
internal fun defaultPlace(tracks: List<Format>): Int =
    tracks.indexOfFirst { it.selectionFlags and C.SELECTION_FLAG_DEFAULT != 0 }.coerceAtLeast(0)

internal fun Tracks.of(kind: TrackKind): List<Tracks.Group> = groups.filter { it.type == kind.type }

internal val Tracks.Group.format: Format get() = getTrackFormat(0)

/** For the core. ExoPlayer knows no index of FFmpeg. */
internal fun Tracks.described(): List<MediaTrack> = groups.mapNotNull { group ->
    val format = group.format
    MediaTrack(
        kind = KINDS[group.type] ?: return@mapNotNull null,
        stream = null,
        language = format.language.orEmpty(),
        title = format.label.orEmpty(),
        codec = format.codec.orEmpty(),
        channels = format.channelCount.coerceAtLeast(0),
        isDefault = format.selectionFlags and C.SELECTION_FLAG_DEFAULT != 0,
        isCommentary = format.roleFlags and C.ROLE_FLAG_COMMENTARY != 0,
        isForced = format.selectionFlags and C.SELECTION_FLAG_FORCED != 0,
        isSdh = format.roleFlags and C.ROLE_FLAG_DESCRIBES_MUSIC_AND_SOUND != 0,
        hasPictures = format.media in PICTURES,
        plays = group.isSelected,
    )
}
