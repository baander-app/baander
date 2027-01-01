import type { PlaybackCommandResource, PlaybackMediaResource, PlaybackViewingContextResource } from '@/shared/api-client/gen/endpoints'
import type { PlaybackMediaKind } from './playback-protocol'

/** How long a control keeps the chosen volume without a report from the playing device. */
export const VOLUME_REPORT_WAIT_MS = 4000

/** Previous starts a song over once it has played for longer than this. */
export const RESTART_AFTER_SECONDS = 3

export interface PlaybackObservation {
  observedState: 'playing' | 'paused' | 'stopped' | 'unknown'
  position: number
  volume?: number
  /** How fast a book or an episode plays. */
  rate?: number
}

export interface PlaybackExecutionAdapter {
  readonly kind: PlaybackMediaKind
  readonly supportsVolume: boolean
  readonly supportsSubtitles?: boolean
  readonly localRecovery?: {
    readonly eligible: boolean
    fence(): PlaybackObservation | null
    rearmAfterRegistration(): void
  }
  prepare(payload: PlaybackCommandResource['payload'], signal: AbortSignal): Promise<void>
  execute(command: PlaybackCommandResource, signal: AbortSignal): Promise<PlaybackObservation>
  quiesce(signal: AbortSignal): Promise<PlaybackObservation>
  /**
   * Lets go of media that was prepared and never started, and of what preparing it allocated on
   * the server. Without it the runner stops the prepared media as it would stop played media.
   */
  release?(signal: AbortSignal): Promise<PlaybackObservation>
  observe(): PlaybackObservation
  /** Whether the position observed is one in this medium. While a load is on its way, or after it failed, it is one in the medium before. */
  holds?(publicId: string): boolean
  /** Sets the volume of this tab's output without a command, while no destination is active. */
  setVolume?(volume: number): void
}

export interface VideoIntroSeekTarget {
  videoId: string
  viewing: PlaybackViewingContextResource | null
  destinationId: string | null
  incarnationId: string | null
}

export class EpisodeAdvanceSuperseded extends Error {}

/** The listener gave up a playback request before this tab started it, and its transfer failed. */
export class PlaybackPreparationAbandoned extends Error {}

/** An intent captured for a source or destination that changed before it ran; nothing was sent. */
export class PlaybackIntentRefused extends Error {}

interface EpisodeIntentSource {
  requestId: string
  incarnationId: string
  sourceGeneration: string
  sourceEpisodeId: string
  sourceVideoId: string
}

export interface EpisodeAdvanceIntent extends EpisodeIntentSource {
  action: 'advance-episode'
  targetEpisodeId: string
  targetVideoId: string
  naturalEnd: boolean
}

export interface EpisodeCancellationIntent extends EpisodeIntentSource {
  action: 'cancel-episode-advance'
}

export interface VideoEndPauseIntent {
  action: 'pause-video-at-end'
  incarnationId: string
  videoId: string
  viewing: PlaybackViewingContextResource | null
  generation: string | null
}

export type PlaybackIntent =
  | EpisodeAdvanceIntent
  | EpisodeCancellationIntent
  | {
      action: 'load'; media: PlaybackMediaResource; queue?: string[]; currentTrackIndex?: number; position?: number; desiredState?: 'playing' | 'paused' | 'stopped'; preferLocalWhenStopped?: true
      /** Of a book or an episode. Without it the same item keeps its rate, and another one plays at 1. */
      rate?: number
      /** Aborted when the listener gives the request up: a transfer it opened for this tab then fails before it starts. */
      abandon?: AbortSignal
      /** Which copy of the song in the session's queue, counted from 0. Without it the current copy, or else the first. */
      occurrence?: number
    }
  /** `song` is what the music player shows while the session holds a film: it plays unless a device has that film open. */
  | { action: 'play'; song?: { publicId: string; position: number } }
  | { action: 'pause' | 'stop' }
  | { action: 'stop-local-video'; incarnationId: string; videoId: string }
  | VideoEndPauseIntent
  | { action: 'next' | 'previous'; navigation?: { shuffle: boolean; repeat: 'off' | 'all' | 'one'; shuffleBag: number[]; unavailablePublicIds: string[] } }
  | { action: 'queue'; queue: string[]; currentTrackIndex: number }
  | { action: 'queue'; operation: PlaybackQueueOperation }
  | { action: 'seek'; position: number }
  | { action: 'seek-intro'; position: number; expected: VideoIntroSeekTarget }
  | { action: 'volume'; volume: number }
  /** From 0.5 to 3 in steps of 0.05, while the session holds a book or an episode. */
  | { action: 'rate'; rate: number }
  | { action: 'subtitle'; media: PlaybackMediaResource; expected: VideoIntroSeekTarget; persistSubtitlePreference?: boolean }

export type PlaybackQueueOperation =
  | { type: 'clear' }
  | { type: 'append'; tracks: string[] }
  | { type: 'insert'; tracks: string[]; afterPublicId: string | null; afterOccurrence?: number }
  | { type: 'remove'; publicId: string; occurrence?: number }
  /** Puts a cleared queue back. Its music goes on as `playback` says, unless something else plays by then. */
  | { type: 'restore'; tracks: string[]; currentTrackIndex: number; playback?: { position: number; desiredState: 'playing' | 'paused' } }
  | { type: 'reorder'; publicId: string; occurrence?: number; beforePublicId: string | null; beforeOccurrence?: number }

const adapters = new Map<PlaybackMediaKind, PlaybackExecutionAdapter>()
let outsideSession: (() => boolean) | undefined
let intentHandler: ((intent: PlaybackIntent) => Promise<void>) | undefined

/** What says that something else is to play or to go on elsewhere. The other intents leave that as it is. */
const LISTENER_ACTIONS = ['load', 'play', 'pause', 'stop', 'seek', 'next', 'previous'] as const
export type ListenerAction = (typeof LISTENER_ACTIONS)[number]

const actionWatchers = new Set<(action: ListenerAction) => void>()

/** Tells of everything that the listener does to playback in this tab, before it is sent. */
export function onListenerAction(watcher: (action: ListenerAction) => void): () => void {
  actionWatchers.add(watcher)
  return () => { actionWatchers.delete(watcher) }
}

/** For an action that sends no intent at once, such as the start of a station. */
export function announceListenerAction(action: ListenerAction): void {
  for (const watcher of [...actionWatchers]) watcher(action)
}

export function registerPlaybackAdapter(adapter: PlaybackExecutionAdapter): () => void {
  adapters.set(adapter.kind, adapter)
  return () => {
    if (adapters.get(adapter.kind) === adapter) adapters.delete(adapter.kind)
  }
}

export function getPlaybackAdapter(kind: PlaybackMediaKind): PlaybackExecutionAdapter | undefined {
  return adapters.get(kind)
}

/** Names sound that this tab plays outside the playback session, such as a radio station. */
export function registerOutsideSession(plays: () => boolean): () => void {
  outsideSession = plays
  return () => {
    if (outsideSession === plays) outsideSession = undefined
  }
}

export function playsOutsideSession(): boolean {
  return outsideSession?.() ?? false
}

/** Asks for what the listener wants. */
export function requestPlayback(intent: PlaybackIntent): Promise<void> {
  const action = LISTENER_ACTIONS.find(name => name === intent.action)
  if (action !== undefined) announceListenerAction(action)

  return sendPlaybackIntent(intent)
}

/** Asks for what follows by itself, such as the stop at the end of a book. */
export function sendPlaybackIntent(intent: PlaybackIntent): Promise<void> {
  return intentHandler ? intentHandler(intent) : Promise.reject(new Error('Playback connection is unavailable.'))
}

export function registerPlaybackIntentHandler(handler: (intent: PlaybackIntent) => Promise<void>): () => void {
  intentHandler = handler
  return () => {
    if (intentHandler === handler) intentHandler = undefined
  }
}


export function getPlaybackAdapters(): PlaybackExecutionAdapter[] {
  return [...adapters.values()]
}
