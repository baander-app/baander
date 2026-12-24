import type { SubtitlePreference } from './subtitle-selection'

export interface PresentationChoice {
  id: string
  label: string
}

export interface AudioPresentation {
  audioStreamIndex: number | null
  audioOffsetMs: number
}

export interface VideoPresentationCommands {
  setQuality(id: string): Promise<void>
  setSubtitle(id: SubtitlePreference): void
  setSubtitleOffset(ms: number): void
  setSubtitleAppearance?(size: 'small' | 'normal' | 'large', background: boolean): void
  setAudio(index: number | null, offsetMs: number): Promise<void>
}

export interface VideoPresentationSettings extends AudioPresentation {
  qualityLimits: {
    maxWidth?: number | null
    maxHeight?: number | null
  }
  /** Whether the last delivery decision found the source quality playable on this destination. */
  sourceQualityAvailable: boolean
  quality: string
  pendingQuality: string | null
  currentQuality: string | null
  subtitles: PresentationChoice[]
  subtitle: SubtitlePreference
  /** The chosen subtitle takes the server long to prepare. It appears when it is ready. */
  subtitlePreparing?: boolean
  subtitleOffsetMs: number
  subtitleSize?: 'small' | 'normal' | 'large'
  subtitleBackground?: boolean
  pendingAudio: AudioPresentation | null
  bufferedUntil: number
}

export const initialVideoSettings = (): VideoPresentationSettings => ({
  qualityLimits: {},
  sourceQualityAvailable: false,
  quality: 'auto',
  pendingQuality: null,
  currentQuality: null,
  subtitles: [],
  subtitle: 'off',
  subtitlePreparing: false,
  subtitleOffsetMs: 0,
  subtitleSize: 'normal',
  subtitleBackground: true,
  audioStreamIndex: null,
  audioOffsetMs: 0,
  pendingAudio: null,
  bufferedUntil: 0
})

export function assertTimingOffset(ms: number) {
  if (!Number.isInteger(ms) || Math.abs(ms) > 10000) {
    throw new Error(
      'Timing correction must be an integer between -10000 and 10000 ms.'
    )
  }
}
