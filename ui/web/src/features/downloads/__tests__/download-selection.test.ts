import { describe, expect, it } from 'vitest'
import type { DownloadChoicesResource, DownloadPresetResource } from '@/shared/api-client/gen/endpoints'
import { languageKey, presetTracks, resolvePreset } from '../services/download-selection'

type Resolutions = DownloadChoicesResource['resolutions']
type AudioTrack = DownloadChoicesResource['audioTracks'][number]
type SubtitleTrack = DownloadChoicesResource['subtitleTracks'][number]
type Preset = DownloadPresetResource['choices']

const LADDER = [['720p', 1280, 720], ['1080p', 1920, 1080], ['4K', 3840, 2160], ['8K', 7680, 4320]] as const

/** The resolutions of a source with this frame, for a member whose limit is the tier `cap`. */
function resolutions(width: number, height: number, cap = '8K'): Resolutions {
  const limit = LADDER.findIndex(([id]) => id === cap)
  return [
    { id: 'source', width, height, available: true, reason: null },
    ...LADDER.map(([id, tierWidth, tierHeight], place): Resolutions[number] => {
      const reason = tierWidth > width && tierHeight > height ? 'above_source' : place > limit ? 'user_cap' : null
      return { id, width: tierWidth, height: tierHeight, available: reason === null, reason }
    }),
  ]
}

function audio(streamIndex: number, language: string | null, isDefault = false): AudioTrack {
  return { streamIndex, language, default: isDefault, codec: 'aac', channels: 2, title: '', action: 'copy' }
}

function subtitle(key: string, language: string, overrides: Partial<SubtitleTrack> = {}): SubtitleTrack {
  return {
    key,
    language,
    codec: 'subrip',
    title: '',
    default: false,
    forced: false,
    sdh: false,
    delivery: 'soft',
    reason: null,
    ...overrides,
  }
}

function choices(overrides: Partial<DownloadChoicesResource> = {}): DownloadChoicesResource {
  const codec = (name: 'h264' | 'hevc' | 'av1', reason: 'above_source' | 'server_cannot_encode' | null) => ({
    codec: name,
    available: true,
    reason: null,
    rateModes: [],
    hdr: { available: reason === null, reason, rateModes: [] },
  })
  return {
    video: 'VideoPublicId00000001',
    original: { available: true, reason: null },
    resolutions: resolutions(3840, 2160),
    codecs: [codec('h264', 'server_cannot_encode'), codec('hevc', null), codec('av1', 'above_source')],
    audioTracks: [audio(1, 'en'), audio(2, 'en', true), audio(3, 'da')],
    subtitleTracks: [],
    ...overrides,
  }
}

function preset(overrides: Partial<Preset> = {}): Preset {
  return {
    resolution: '1080p',
    videoCodec: 'hevc',
    rateMode: 'quality',
    rateValue: 3,
    audioLanguages: [],
    subtitleLanguage: null,
    burnInSubtitles: false,
    keepHdr: false,
    ...overrides,
  }
}

describe('a preset’s resolution', () => {
  it.each([
    ['a tier below the source', '1080p', resolutions(3840, 2160), '1080p'],
    ['the tier of the source’s own frame', '1080p', resolutions(1920, 1080), '1080p'],
    ['the source’s own frame when no tier has it', '1080p', resolutions(1920, 800), 'source'],
    ['a smaller source as it is', '4K', resolutions(1280, 720), '720p'],
    ['a frame just above a tier as it is', '4K', resolutions(4096, 2304), 'source'],
    ['the tier for a much larger frame', '4K', resolutions(7680, 4320), '4K'],
    ['the source size', 'source', resolutions(3840, 2160), 'source'],
    ['the next smaller tier under the member’s limit', '4K', resolutions(7680, 4320, '1080p'), '1080p'],
  ])('takes %s', (_name, wanted, offered, expected) => {
    expect(resolvePreset(preset({ resolution: wanted }), choices({ resolutions: offered })).resolution).toBe(expected)
  })

  it('keeps a tier that is refused for another reason, for the member to see', () => {
    const offered = resolutions(3840, 2160).map(item => (item.id === '1080p'
      ? { ...item, available: false, reason: 'quality_policy' as const }
      : item))
    expect(resolvePreset(preset(), choices({ resolutions: offered })).resolution).toBe('1080p')
  })
})

describe('a preset’s audio', () => {
  it('takes one track per language in the preset’s order, the video’s default one first within a language', () => {
    expect(resolvePreset(preset({ audioLanguages: ['dan', 'eng'] }), choices()).audioStreams).toEqual([3, 2])
  })

  it('takes a second track of a language that is named twice', () => {
    expect(resolvePreset(preset({ audioLanguages: ['en', 'en'] }), choices()).audioStreams).toEqual([2, 1])
  })

  it('takes the default track, or the first, when the video has none of the languages', () => {
    const french = preset({ audioLanguages: ['fr'] })
    expect(resolvePreset(french, choices()).audioStreams).toEqual([2])
    expect(resolvePreset(french, choices({ audioTracks: [audio(4, 'en'), audio(5, 'da')] })).audioStreams).toEqual([4])
    expect(resolvePreset(french, choices({ audioTracks: [] })).audioStreams).toEqual([])
  })
})

describe('a preset’s subtitles', () => {
  const offered = choices({
    subtitleTracks: [
      subtitle('forced', 'en', { forced: true, default: true }),
      subtitle('image', 'en', { delivery: 'burn_in', reason: 'image_subtitle', default: true }),
      subtitle('plain', 'eng'),
      subtitle('danish', 'da', { delivery: 'burn_in', reason: 'image_subtitle' }),
    ],
  })

  it('carries the text track in the language, a forced or SDH one last', () => {
    expect(resolvePreset(preset({ subtitleLanguage: 'en' }), offered))
      .toMatchObject({ subtitles: ['plain'], burnInSubtitle: null })
  })

  it('burns in a track of any kind', () => {
    expect(resolvePreset(preset({ subtitleLanguage: 'en', burnInSubtitles: true }), offered))
      .toMatchObject({ subtitles: [], burnInSubtitle: 'image' })
  })

  it('leaves out an image track that is not burned in, and a language the video lacks', () => {
    expect(resolvePreset(preset({ subtitleLanguage: 'da' }), offered).subtitles).toEqual([])
    expect(resolvePreset(preset({ subtitleLanguage: 'fr', burnInSubtitles: true }), offered))
      .toMatchObject({ subtitles: [], burnInSubtitle: null })
  })
})

it('keeps a preset’s HDR except for an SDR source', () => {
  expect(resolvePreset(preset({ keepHdr: true }), choices()).keepHdr).toBe(true)
  expect(resolvePreset(preset({ keepHdr: true, videoCodec: 'h264' }), choices()).keepHdr).toBe(true)
  expect(resolvePreset(preset({ keepHdr: true, videoCodec: 'av1' }), choices()).keepHdr).toBe(false)
})

it('names the languages of the chosen tracks in a preset', () => {
  const offered = choices({
    audioTracks: [audio(1, 'eng'), audio(2, 'en'), audio(3, null), audio(4, 'da')],
    subtitleTracks: [subtitle('s0', 'da'), subtitle('s1', 'en')],
  })
  expect(presetTracks({ audioStreams: [4, 1, 2, 3], subtitles: ['s1', 's0'], burnInSubtitle: null }, offered))
    .toEqual({ audioLanguages: ['da', 'eng'], subtitleLanguage: 'en', burnInSubtitles: false })
  expect(presetTracks({ audioStreams: [], subtitles: ['s1'], burnInSubtitle: 's0' }, offered))
    .toEqual({ audioLanguages: [], subtitleLanguage: 'da', burnInSubtitles: true })
})

it('compares languages as the server does', () => {
  expect(['eng', 'EN', 'pt_BR', 'por-br', 'ger', '', 'not a tag'].map(languageKey))
    .toEqual(['en', 'en', 'pt-br', 'pt-br', 'de', 'und', 'und'])
})
