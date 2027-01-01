import type { SongEntry } from '@/features/catalog/types'
import type { OwnershipStamp } from '@/shared/live/ownership'
import type { LeftSong } from './left-song'

export interface Track {
  publicId: string
  title: string
  available?: boolean
  artistName?: string
  albumName?: string
  /** Release language stored on the album, unchanged. Tracks queued before it was carried lack it. */
  albumLanguage?: string
  albumPublicId?: string
  duration?: number
}

export type RepeatMode = 'off' | 'all' | 'one'

/** What the listener sees while an interrupted track recovers. */
export type PlaybackRecovery = 'none' | 'reconnecting' | 'tap-to-resume'

/** How the active stream stopped: a media error, or no progress without one. */
export type PlaybackInterruption = 'error' | 'stall'

export interface PlayerPreferences {
  shuffle: boolean
  repeat: RepeatMode
  crossfadeEnabled: boolean
  crossfadeDuration: number
  volume: number
  muted: boolean
}

export interface PlayerVolumeRequest {
  /** The volume the listener chose, until the playing device reports it or the wait for that report ends. */
  requestedVolume: number | null
}

/** A queue that the listener cleared, as it was then. */
export interface ClearedQueue {
  /** The device that plays carries out a wish, or refuses it, some time after it was asked. */
  stage: 'clearing' | 'empty' | 'undoing'
  queue: Track[]
  currentIndex: number
  /** Missing when the current track could not play. */
  playback?: { position: number; desiredState: 'playing' | 'paused' }
  owner: OwnershipStamp
}

export interface PlayerClearedQueue {
  /** What `undoClearQueue` puts back in stage `empty`, until there is another queue or another account. */
  clearedQueue: ClearedQueue | null
}

export interface PlayerLeftSong {
  /** Set while the session's media is not a song of this player. */
  leftSong: LeftSong | null
}

export interface PlayerQueueState {
  queue: Track[]
  currentIndex: number
  currentTrack: Track | null
  shuffleBag: number[]
}

export interface PlayerPlaybackState {
  playbackExecutionActive: boolean
  isPlaying: boolean
  duration: number
  audioElement: HTMLAudioElement | null
  playbackRecovery: PlaybackRecovery
}

export interface PlayerQueueActions {
  applyQueueSnapshot: (queue: Track[], index: number) => void
  playTrack: (track: Track, queue?: Track[]) => void
  playTrackFromList: (songs: SongEntry[], position: number) => void
  addToQueue: (track: Track) => void
  insertAfterCurrent: (tracks: Track[]) => void
  reorderQueue: (fromIndex: number, toIndex: number) => void
  playNext: () => void
  adoptPreloadedNext: (element: HTMLAudioElement, expectedCurrentId: string, expectedNextId: string) => boolean
  playPrevious: () => void
  removeFromQueue: (index: number) => void
  clearQueue: () => void
  restoreQueue: (queue: Track[], currentIndex: number, position: number) => void
}

export interface PlayerPlaybackActions {
  observePlaybackState: (patch: Partial<PlayerPlaybackState & PlayerQueueState & PlayerLeftSong>) => void
  observeListeningVolume: (volume: number) => void
  setPlaybackExecutionActive: (active: boolean) => void
  replayCurrentTrack: () => void
  /** Replace the current track's original stream after the browser rejected its format. */
  switchToTranscodedStream: () => void
  /**
   * The active element's stream failed or stalled. An outage starts a retry that resumes the
   * same track at its position; otherwise `onServerUp` sends the error down the existing paths.
   */
  interruptPlayback: (element: HTMLAudioElement, cause: PlaybackInterruption, onServerUp: () => void) => void
  setIsPlaying: (playing: boolean) => void
  setDuration: (duration: number) => void
  seekTo: (time: number) => void
  setAudioElement: (element: HTMLAudioElement | null) => void
}

export interface PlayerPreferenceActions {
  applyPreferences: (preferences: Partial<PlayerPreferences>) => void
  setShuffle: (enabled: boolean) => void
  setRepeat: (mode: RepeatMode) => void
  toggleShuffle: () => void
  toggleRepeat: () => void
  setCrossfadeEnabled: (enabled: boolean) => void
  setCrossfadeDuration: (duration: number) => void
  setVolume: (volume: number) => void
  setMuted: (muted: boolean) => void
  toggleMute: () => void
}

export type PlayerRuntimeActions = PlayerQueueActions & PlayerPlaybackActions & PlayerPreferenceActions

export type PlayerState = PlayerQueueState & PlayerPlaybackState & PlayerPreferences & PlayerVolumeRequest & PlayerClearedQueue & PlayerLeftSong
  & PlayerQueueActions & PlayerPlaybackActions & PlayerPreferenceActions
  & {
    undoClearQueue: () => void
    /** Plays the song at this place of the queue, which can hold the same song several times. */
    playQueueIndex: (index: number) => void
    runtimeActions: PlayerRuntimeActions
  }
export type PersistedPlayerState = PlayerPreferences & Pick<PlayerQueueState, 'queue' | 'currentIndex'> & PlayerLeftSong

/** Slices share one commit so queue, selection, and preferences change atomically. */
export interface PlayerSliceContext {
  get: () => PlayerState
  commit: (patch: Partial<PlayerState>) => void
}
