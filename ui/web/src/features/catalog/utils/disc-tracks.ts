import type { DiscMenuTitle } from '../api/disc-menu-api'
import type { VideoPlaybackInformation } from '../hooks/use-video-playback-information'

/** The playback tracks that carry the audio and subtitle a disc menu chose. */
export interface DiscTrackChoice {
  /** The playback audio track's stream index; null keeps the default audio. */
  audioIndex: number | null
  /** The playback subtitle track's key, `off` when the disc shows none, null when no track carries it. */
  subtitleKey: string | null
}

interface StreamTrack {
  language: string | null
}

/**
 * The primary language subtag of a stored code. Locale canonicalisation reads ISO 639-1 codes
 * such as `en` as they are and maps ISO 639-2/B and /T codes such as `eng`, `fre` and `ger` to
 * them, so the disc's two-letter codes compare with the probe's three-letter ones.
 */
function primaryLanguage(code: string | null): string | null {
  if (code === null || code.trim() === '' || code === 'und') {
    return null
  }

  try {
    return new Intl.Locale(code.trim()).language.toLowerCase()
  } catch {
    return null
  }
}

/**
 * The track that plays a disc's logical stream. A DVD title's playback tracks list its streams in
 * logical stream order, so the stream number is the track's place in the list when the disc
 * declares every stream. The language checks that place: a track of another language there means
 * the list skips an undeclared stream, and the stream is then found among the tracks of its
 * language, at the place it has among the tracks of that language before it.
 */
function streamTrack<T extends StreamTrack>(tracks: readonly T[], stream: number, language: string | null): T | null {
  const wanted = primaryLanguage(language)
  const placed = tracks[stream] ?? null

  if (wanted === null || (placed !== null && [wanted, null].includes(primaryLanguage(placed.language)))) {
    return placed
  }

  const sameLanguage = tracks.filter(track => primaryLanguage(track.language) === wanted)
  const before = tracks.slice(0, stream).filter(track => primaryLanguage(track.language) === wanted).length

  return sameLanguage[Math.min(before, sameLanguage.length - 1)] ?? placed
}

/**
 * Maps the audio and subtitle a disc menu chose onto the playback information of the title it
 * started. Subtitles map onto the title's embedded tracks only, which hold the disc's subpicture
 * streams in logical order.
 */
export function discTrackChoice(information: VideoPlaybackInformation, title: DiscMenuTitle): DiscTrackChoice {
  const audio = title.audioStream === null
    ? null
    : streamTrack(information.audioTracks, title.audioStream, title.audioLanguage)
  const embedded = information.subtitleTracks.filter(track => track.sourceKind === 'embedded')
  const subtitle = title.subtitleStream === null
    ? null
    : streamTrack(embedded, title.subtitleStream, title.subtitleLanguage)

  return {
    audioIndex: audio?.index ?? null,
    subtitleKey: title.subtitleStream === null ? 'off' : (subtitle?.key ?? null)
  }
}
