import type {
  DownloadChoicesResource,
  DownloadPresetChoicesRequest,
  DownloadPresetResource,
} from '@/shared/api-client/gen/endpoints'

type Resolution = DownloadChoicesResource['resolutions'][number]
type SubtitleTrack = DownloadChoicesResource['subtitleTracks'][number]

/** The tracks a conversion takes: the first of each list is the default one of the file. */
export interface TrackSelection {
  audioStreams: number[]
  subtitles: string[]
  /** The one track that becomes part of the picture; it is then not in `subtitles`. */
  burnInSubtitle: string | null
}

export interface ResolvedPreset extends TrackSelection {
  resolution: string
  keepHdr: boolean
}

const SOURCE: Resolution['id'] = 'source'

/** The server's ladder, the smallest frame first. */
const TIERS = [
  { id: '360p', pixels: 640 * 360 },
  { id: '480p', pixels: 854 * 480 },
  { id: '720p', pixels: 1280 * 720 },
  { id: '1080p', pixels: 1920 * 1080 },
  { id: '1440p', pixels: 2560 * 1440 },
  { id: '4K', pixels: 3840 * 2160 },
  { id: '6K', pixels: 6144 * 3456 },
  { id: '8K', pixels: 7680 * 4320 },
  { id: '10K', pixels: 10240 * 5760 },
  { id: '12K', pixels: 12288 * 6912 },
]

/** Every tier covers a frame that is larger by the same margin: 4096 × 2304 still counts as 4K. */
const COVERED_BY_4K = 4096 * 2304
const FRAME_OF_4K = 3840 * 2160

const LANGUAGE_CODES: Record<string, string> = {
  eng: 'en', dan: 'da', deu: 'de', ger: 'de', fra: 'fr', fre: 'fr', spa: 'es', ita: 'it', por: 'pt',
  nld: 'nl', dut: 'nl', nor: 'no', nob: 'nb', nno: 'nn', swe: 'sv', fin: 'fi', isl: 'is', ice: 'is',
  pol: 'pl', ces: 'cs', cze: 'cs', slk: 'sk', slo: 'sk', hun: 'hu', ron: 'ro', rum: 'ro', ell: 'el',
  gre: 'el', tur: 'tr', rus: 'ru', ukr: 'uk', ara: 'ar', heb: 'he', hin: 'hi', jpn: 'ja', kor: 'ko',
  zho: 'zh', chi: 'zh',
}

/** A language tag in the form in which the server compares two of them. */
export function languageKey(language: string | null): string {
  const [code, ...rest] = (language ?? '').trim().replaceAll('_', '-').toLowerCase().split('-')
  const key = [LANGUAGE_CODES[code] ?? code, ...rest].join('-')
  return /^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/.test(key) ? key : 'und'
}

export function isTextTrack(track: SubtitleTrack): boolean {
  return track.delivery === 'soft'
}

/** The chosen tracks, the video's default one first: a player begins with the first track of a file. */
export function inFileOrder<Track extends { default: boolean }, Key>(
  tracks: readonly Track[],
  keyOf: (track: Track) => Key,
  chosen: readonly Key[],
): Key[] {
  const kept = tracks.filter(track => chosen.includes(keyOf(track)))
  return [...kept.filter(track => track.default), ...kept.filter(track => !track.default)].map(keyOf)
}

export function defaultAudioStreams({ audioTracks }: DownloadChoicesResource): number[] {
  const track = audioTracks.find(item => item.default) ?? audioTracks.at(0)
  return track ? [track.streamIndex] : []
}

/** What a preset asks for, as the server resolves it when a download starts from the preset. */
export function resolvePreset(preset: DownloadPresetResource['choices'], choices: DownloadChoicesResource): ResolvedPreset {
  const subtitle = subtitleFor(preset, choices)
  const codec = choices.codecs.find(item => item.codec === preset.videoCodec)
  return {
    resolution: resolutionFor(preset.resolution, choices.resolutions),
    audioStreams: audioFor(preset.audioLanguages, choices),
    subtitles: subtitle !== null && !preset.burnInSubtitles ? [subtitle] : [],
    burnInSubtitle: preset.burnInSubtitles ? subtitle : null,
    keepHdr: preset.keepHdr && codec !== undefined && codec.hdr.reason !== 'above_source',
  }
}

/** The part of a preset that names tracks: their languages in place of this video's own tracks. */
export function presetTracks(
  { audioStreams, subtitles, burnInSubtitle }: TrackSelection,
  choices: DownloadChoicesResource,
): Pick<DownloadPresetChoicesRequest, 'audioLanguages' | 'subtitleLanguage' | 'burnInSubtitles'> {
  const languages = new Map<string, string>()
  for (const stream of audioStreams) {
    const language = choices.audioTracks.find(track => track.streamIndex === stream)?.language
    if (language && !languages.has(languageKey(language))) languages.set(languageKey(language), language)
  }
  const key = burnInSubtitle ?? subtitles.at(0)
  return {
    audioLanguages: [...languages.values()],
    subtitleLanguage: choices.subtitleTracks.find(track => track.key === key)?.language ?? null,
    burnInSubtitles: burnInSubtitle !== null,
  }
}

/**
 * A preset's resolution is a ceiling: a source that is not larger keeps its own frame, and a tier
 * above the source or the member's limit gives way to the next smaller one.
 */
function resolutionFor(wanted: string, resolutions: readonly Resolution[]): string {
  const source = resolutions.find(item => item.id === SOURCE)
  const ceiling = wanted === SOURCE ? TIERS.length - 1 : TIERS.findIndex(tier => tier.id === wanted)
  const smaller = TIERS.slice(0, ceiling + 1).reverse().map(tier => tier.id)
  const candidates = wanted === SOURCE
    ? [SOURCE, ...smaller]
    : [source && placeOfFrame(source) <= ceiling ? sourceFrame(source, resolutions) : wanted, ...smaller]
  return candidates.find(id => {
    const offered = resolutions.find(item => item.id === id)
    return offered !== undefined && offered.reason !== 'above_source' && offered.reason !== 'user_cap'
  }) ?? wanted
}

/** The place of the smallest tier that covers the frame, or of the largest tier. */
function placeOfFrame({ width, height }: Resolution): number {
  const place = TIERS.findIndex(tier => tier.pixels * COVERED_BY_4K >= width * height * FRAME_OF_4K)
  return place < 0 ? TIERS.length - 1 : place
}

/** The source's own frame, under the name of the tier that has the same one. */
function sourceFrame(source: Resolution, resolutions: readonly Resolution[]): string {
  const tier = resolutions.find(item =>
    item.id !== SOURCE && item.width === source.width && item.height === source.height)
  return (tier ?? source).id
}

/** One track per language, in the preset's order. */
function audioFor(languages: readonly string[], choices: DownloadChoicesResource): number[] {
  const remaining = [...choices.audioTracks]
  const chosen: number[] = []
  for (const language of languages) {
    const track = firstOf(remaining, language, item => item.default ? 0 : 1)
    if (!track) continue
    chosen.push(track.streamIndex)
    remaining.splice(remaining.indexOf(track), 1)
  }
  return chosen.length > 0 ? chosen : defaultAudioStreams(choices)
}

/** A track that is burned in can be an image; a forced or SDH track comes after a plain one. */
function subtitleFor(preset: DownloadPresetResource['choices'], choices: DownloadChoicesResource): string | null {
  if (preset.subtitleLanguage === null) return null
  const tracks = choices.subtitleTracks.filter(track => preset.burnInSubtitles || isTextTrack(track))
  const track = firstOf(tracks, preset.subtitleLanguage, item =>
    (item.forced || item.sdh ? 2 : 0) + (item.default ? 0 : 1))
  return track?.key ?? null
}

/** The first track of the language with the lowest rank. */
function firstOf<Track extends { language: string | null }>(
  tracks: readonly Track[],
  language: string,
  rank: (track: Track) => number,
): Track | undefined {
  return tracks
    .filter(track => languageKey(track.language) === languageKey(language))
    .toSorted((left, right) => rank(left) - rank(right))
    .at(0)
}
