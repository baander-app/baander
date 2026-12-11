import type { PlaybackViewingContextResource } from '@/shared/api-client/gen/endpoints'
import { create } from 'zustand'
import {
  initialVideoSettings,
  type VideoPresentationSettings,
  type VideoPresentationCommands
} from '../hooks/video-presentation'
import {
  abandonPlayWait,
  abandonUnjoinedWait,
  requestWait,
  type PlaybackWaiting
} from '../hooks/playback-waiting'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'

type WaitingTransition = (current: PlaybackWaiting | null) => PlaybackWaiting | null

export interface VideoPresentation extends VideoPresentationSettings {
  commands: VideoPresentationCommands | null
  controlsAvailable: boolean
  videoId: string
  viewing: PlaybackViewingContextResource | null
  host: HTMLDivElement | null
  cinemaAttached: boolean
  duration: number
  currentTime: number
  pendingSeekPosition: number | null
  state: string | null
  error: string | null
  /** The wait for the picture the viewer is shown, from the input until a frame at its target plays. */
  waiting: PlaybackWaiting | null
  episodeCountdown: { generation: string; title: string; seconds: number; cancel: () => void } | null
  select: (videoId: string, viewing?: PlaybackViewingContextResource) => void
  publish: (
    values: Partial<
      Omit<
        VideoPresentation,
        | 'select'
        | 'publish'
        | 'reportError'
        | 'dismissError'
        | 'waiting'
        | 'beginWaiting'
        | 'abandonWaiting'
        | 'updateWaiting'
      >
    >
  ) => void
  reportError: (error: unknown) => void
  /** Clears the shown error only while it is still this message; any other error stays. */
  dismissError: (message: string) => void
  /**
   * Shows a skip or a start at once, before its request leaves for the playback session. A Play
   * begins a new wait; a skip moves the wait in progress to its target and keeps its start time.
   * The cinema overlay's seek and the detail pages' Play call it right before `requestPlayback`;
   * the player takes the wait over when the command reaches it. `at` is the input's
   * `performance.now()` time.
   */
  beginWaiting: (cause: 'skip' | 'start', target: number | null, at?: number) => void
  /** Ends the wait begun at `startedAt` while no player has taken it over: its Play was left. */
  abandonWaiting: (startedAt: number) => void
  /** Applies a player transition to the waiting value. */
  updateWaiting: (transition: WaitingTransition) => void
}

/** The waiting value owns its captured frame: one that leaves the value is released. */
function releasePicture(previous: PlaybackWaiting | null, next: PlaybackWaiting | null) {
  if (previous?.picture && previous.picture !== next?.picture) URL.revokeObjectURL(previous.picture)
}

export const useVideoPresentation = create<VideoPresentation>()(
  withStoreDebug(
    'catalog.video-presentation',
    withNoopGuard((set, get) => {
      const replaceWaiting = (
        values: Partial<VideoPresentation>,
        next: PlaybackWaiting | null
      ) => {
        const previous = get().waiting
        set(next === previous ? values : { ...values, waiting: next })
        releasePicture(previous, next)
      }
      return {
        ...initialVideoSettings(),
        commands: null,
        controlsAvailable: false,
        videoId: '',
        viewing: null,
        host: null,
        cinemaAttached: false,
        duration: 0,
        currentTime: 0,
        pendingSeekPosition: null,
        state: null,
        error: null,
        waiting: null,
        episodeCountdown: null,
        // The wait a Play began belongs to the video it selects; closing the presentation ends it.
        select: (videoId, viewing) => {
          const state = get()
          const selection: Partial<VideoPresentation> = state.videoId === videoId
            ? { error: null, viewing: viewing ?? null }
            : {
                ...initialVideoSettings(),
                videoId,
                viewing: viewing ?? null,
                error: null,
                commands: null,
                controlsAvailable: false
              }
          replaceWaiting(selection, videoId === '' ? null : state.waiting)
        },
        // The player's failure replaces its wait in the same update, so the error never shows
        // behind the waiting screen and the screen never clears before the error arrives.
        publish: (values) => {
          const state = get()
          const failed = values.state === 'error' && state.state !== 'error'
          replaceWaiting(values, failed ? null : state.waiting)
        },
        // A request that failed before the player took its wait over leaves nothing to wait for.
        reportError: (error) =>
          replaceWaiting(
            {
              error:
                error instanceof Error ? error.message : 'Video playback failed.'
            },
            abandonUnjoinedWait(get().waiting)
          ),
        dismissError: (message) =>
          set((state) => (state.error === message ? { error: null } : state)),
        beginWaiting: (cause, target, at = performance.now()) =>
          replaceWaiting({}, requestWait(get().waiting, cause, target, at)),
        abandonWaiting: (startedAt) => replaceWaiting({}, abandonPlayWait(get().waiting, startedAt)),
        updateWaiting: (transition) => replaceWaiting({}, transition(get().waiting))
      }
    })
  )
)
