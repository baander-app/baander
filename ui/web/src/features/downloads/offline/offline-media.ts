import type { VideoPlaybackInformation } from '@/features/catalog/hooks/use-video-playback-information'

/** The playback information CinemaSettings and CinemaTimeline read for one offline file. */
export function offlinePlaybackInformation(media: BaanderDownloadMedia): VideoPlaybackInformation {
  return {
    qualityChoices: [],
    audioTracks: media.audioTracks.map((track, index) => ({
      index,
      language: track.language || null,
      title: track.label || null,
      codec: '',
      channels: 0,
      isDefault: track.default,
    })),
    subtitleTracks: media.subtitleTracks.map((track, index) => ({
      key: offlineSubtitleKey(index),
      index,
      sourceKind: 'embedded' as const,
      fontKeys: [],
      language: track.language || null,
      title: track.label || null,
      codec: 'webvtt',
      isDefault: track.default,
      isForced: false,
      isSdh: false,
      isText: true,
    })),
    chapters: media.chapters,
    preview: {
      state: 'unavailable',
      url: null,
      interval: 10,
      width: 160,
      height: 90,
      columns: 10,
      count: 0,
    },
  }
}

export function offlineSubtitleKey(index: number): string {
  return `offline-subtitle-${index}`
}

export function offlineSubtitleIndex(key: string): number {
  const match = /^offline-subtitle-(\d+)$/.exec(key)
  return match === null ? -1 : Number(match[1])
}

export function defaultOfflineAudioIndex(tracks: readonly BaanderDownloadAudioTrack[]): number | null {
  if (tracks.length === 0) return null
  const preferred = tracks.findIndex(track => track.default)
  return preferred >= 0 ? preferred : 0
}

interface AudioTrackListLike {
  readonly length: number
  [index: number]: { enabled: boolean } | undefined
}

/** Enables one of Chromium's exposed audioTracks, when the desktop feature flag is present. */
export function applyOfflineAudioTrack(video: HTMLVideoElement, index: number): void {
  const tracks = (video as HTMLVideoElement & { audioTracks?: AudioTrackListLike }).audioTracks
  if (!tracks || tracks.length === 0) return
  const selected = Math.max(0, Math.min(tracks.length - 1, index))
  for (let current = 0; current < tracks.length; current += 1) {
    const track = tracks[current]
    if (track) track.enabled = current === selected
  }
}

export function offlineSubtitleTracks(
  media: BaanderDownloadMedia,
  information: VideoPlaybackInformation,
) {
  return information.subtitleTracks.map((track, index) => ({
    track,
    cues: media.subtitleTracks[index]?.cues ?? 'WEBVTT\n\n',
  }))
}
