import { describe, expect, it } from 'vitest'
import type { DiscMenuTitle } from '../../api/disc-menu-api'
import type { VideoPlaybackInformation } from '../../hooks/use-video-playback-information'
import { discTrackChoice } from '../disc-tracks'

type SubtitleTrack = VideoPlaybackInformation['subtitleTracks'][number]

function audio(index: number, language: string | null) {
  return { index, language, title: null, codec: 'ac3', channels: 6, isDefault: index === 1 }
}

function subtitle(key: string, language: string | null, sourceKind = 'embedded'): SubtitleTrack {
  return {
    key,
    index: null,
    sourceKind,
    fontKeys: [],
    isSdh: false,
    language,
    title: null,
    codec: 'dvd_subtitle',
    isDefault: false,
    isForced: false,
    isText: false
  }
}

function information(
  audioTracks: ReturnType<typeof audio>[],
  subtitleTracks: SubtitleTrack[] = []
): VideoPlaybackInformation {
  return {
    qualityChoices: [],
    audioTracks,
    subtitleTracks,
    chapters: [],
    preview: { state: 'unavailable', url: null, interval: 0, width: 0, height: 0, columns: 0, count: 0 }
  }
}

function title(changes: Partial<DiscMenuTitle>): DiscMenuTitle {
  return {
    videoPublicId: 'feature-video',
    number: 1,
    sequence: 1,
    chapter: 1,
    startSeconds: 0,
    audioStream: 0,
    audioLanguage: 'en',
    subtitleStream: null,
    subtitleLanguage: null,
    ...changes
  }
}

/**
 * A feature title's tracks as FFmpeg's DVD demuxer lists them: the video stream first, then the
 * audio streams in logical order with ISO 639-2 language tags, then the subpicture streams.
 */
const FEATURE = information(
  [audio(1, 'eng'), audio(2, 'spa'), audio(3, 'fre')],
  [subtitle('s4', 'eng'), subtitle('s5', 'spa')]
)

describe('discTrackChoice', () => {
  it('maps a logical audio stream to the playback track at its place when the languages agree', () => {
    expect(discTrackChoice(FEATURE, title({ audioStream: 0, audioLanguage: 'en' })).audioIndex).toBe(1)
    expect(discTrackChoice(FEATURE, title({ audioStream: 1, audioLanguage: 'es' })).audioIndex).toBe(2)
    expect(discTrackChoice(FEATURE, title({ audioStream: 2, audioLanguage: 'fr' })).audioIndex).toBe(3)
  })

  it('maps the menu\'s Spanish subtitles to the second subpicture track', () => {
    expect(discTrackChoice(FEATURE, title({ subtitleStream: 1, subtitleLanguage: 'es' })).subtitleKey).toBe('s5')
  })

  it('finds the stream among the tracks of its language when the list skips an undeclared stream', () => {
    // The disc declares English, a commentary stream it does not mark available, and French.
    const skipped = information([audio(1, 'eng'), audio(2, 'fre')])

    expect(discTrackChoice(skipped, title({ audioStream: 2, audioLanguage: 'fr' })).audioIndex).toBe(2)
  })

  it('tells two streams of one language apart by their order within that language', () => {
    const commentary = information([audio(1, 'eng'), audio(2, 'ger'), audio(3, 'eng'), audio(4, 'eng')])

    expect(discTrackChoice(commentary, title({ audioStream: 3, audioLanguage: 'en' })).audioIndex).toBe(4)
    expect(discTrackChoice(information([audio(1, 'ger'), audio(2, 'eng'), audio(3, 'eng')]), title({ audioStream: 0, audioLanguage: 'en' })).audioIndex).toBe(2)
  })

  it('trusts the place when either language is unknown', () => {
    const unlabelled = information([audio(1, null), audio(2, 'und')])

    expect(discTrackChoice(unlabelled, title({ audioStream: 1, audioLanguage: 'de' })).audioIndex).toBe(2)
    expect(discTrackChoice(FEATURE, title({ audioStream: 2, audioLanguage: null })).audioIndex).toBe(3)
  })

  it('keeps the default audio when the disc reports no stream or the title has no track for it', () => {
    expect(discTrackChoice(FEATURE, title({ audioStream: null, audioLanguage: null })).audioIndex).toBeNull()
    expect(discTrackChoice(information([]), title({ audioStream: 0 })).audioIndex).toBeNull()
    expect(discTrackChoice(FEATURE, title({ audioStream: 5, audioLanguage: 'ja' })).audioIndex).toBeNull()
  })

  it('maps a subpicture stream onto the embedded subtitle tracks and turns subtitles off when the disc shows none', () => {
    const tracks = information(
      [audio(1, 'eng')],
      [subtitle('x-sidecar', 'en', 'sidecar'), subtitle('s4', 'eng'), subtitle('s5', 'spa')]
    )

    expect(discTrackChoice(tracks, title({ subtitleStream: 1, subtitleLanguage: 'es' })).subtitleKey).toBe('s5')
    expect(discTrackChoice(tracks, title({ subtitleStream: 0, subtitleLanguage: 'en' })).subtitleKey).toBe('s4')
    expect(discTrackChoice(tracks, title({ subtitleStream: null })).subtitleKey).toBe('off')
  })

  it('reports no subtitle track when the title lists none, as disc titles do today', () => {
    const withoutSubtitles = information([audio(1, 'eng'), audio(2, 'spa')])

    expect(discTrackChoice(withoutSubtitles, title({ subtitleStream: 1, subtitleLanguage: 'es' })).subtitleKey).toBeNull()
  })
})
