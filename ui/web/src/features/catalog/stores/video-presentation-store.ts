import type { PlaybackViewingContextResource } from '@/shared/api-client/gen/endpoints'
import { create } from 'zustand'
import {
  initialVideoSettings,
  type VideoPresentationSettings,
  type VideoPresentationCommands
} from '../hooks/video-presentation'
import {
  abandonInputWait,
  abandonUnjoinedWait,
  requestWait,
  type PlaybackWaiting,
  type WaitingTransition
} from '../hooks/playback-waiting'
import { withStoreDebug } from '@/shared/stores/debug'
import { withNoopGuard } from '@/shared/stores/with-noop-guard'

/**
 * A place that shows a party's video: the stage in the main area, or the small picture at the
 * top of the party panel while the member browses.
 */
export type PartyVideoPresenter = 'stage' | 'picture'

/** What the cinema overlay presents, on whichever destination it plays. */
interface PresentedVideo {
  videoId: string
  title: string
  /** A first-party `/api` image or a metadata URL. */
  artwork: string | null
}

interface PartyVideoClaim {
  presenter: PartyVideoPresenter
  container: HTMLElement
}

export interface VideoPresentation extends VideoPresentationSettings {
  commands: VideoPresentationCommands | null
  controlsAvailable: boolean
  videoId: string
  viewing: PlaybackViewingContextResource | null
  /**
   * The player's host element while it presents personal playback, which the cinema overlay
   * moves into its dialog. It is null while a party's video plays in the host: only the party's
   * presenters show that video, because the overlay is a modal dialog that would cover the party.
   */
  host: HTMLDivElement | null
  /** The party whose video the player presents; null while it presents personal playback. */
  party: string | null
  /** The container that shows the party's video now; null while the video plays unseen. */
  partyVideoIn: HTMLElement | null
  /** Whether a watch-party stage is on screen: the picture then stays hidden, and the party sheet peeks. */
  stageShown: boolean
  cinemaAttached: boolean
  presented: PresentedVideo | null
  duration: number
  currentTime: number
  pendingSeekPosition: number | null
  state: string | null
  error: string | null
  /** The wait for the picture the viewer is shown, from the input until a frame at its target plays. */
  waiting: PlaybackWaiting | null
  episodeCountdown: { generation: string; title: string; seconds: number; cancel: () => void } | null
  /**
   * Selects the video the player mounts; selecting '' unmounts it. A remount keeps the wait of the
   * request it serves, so the screen stays up while a failed player is replaced.
   */
  select: (videoId: string, viewing?: PlaybackViewingContextResource, options?: { keepWaiting?: true }) => void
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
        | 'host'
        | 'party'
        | 'partyVideoIn'
        | 'stageShown'
        | 'attachHost'
        | 'presentParty'
        | 'claimPartyVideo'
      >
    >
  ) => void
  /**
   * Makes the element the player's host, parked in `parking` while no presenter shows it.
   * Returns the detach, for when the player goes away.
   */
  attachHost: (host: HTMLDivElement, parking: HTMLElement) => () => void
  /** Names the party whose video the host now plays, or null when it plays personal playback again. */
  presentParty: (party: string | null) => void
  /**
   * Shows the party's video in the container while a party's video plays in the host. A stage
   * outranks a picture, and the newest claim wins among equals, so moving between the stage and
   * the picture moves the one host and never reloads the video. Returns the release.
   */
  claimPartyVideo: (presenter: PartyVideoPresenter, container: HTMLElement) => () => void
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
  /** Ends the wait begun at `startedAt` while no player has taken it over: its input's request ended. */
  abandonWaiting: (startedAt: number) => void
  /** Applies a player transition to the waiting value. */
  updateWaiting: (transition: WaitingTransition) => void
}

/** The waiting value owns its captured frame: one that leaves the value is released. */
function releasePicture(previous: PlaybackWaiting | null, next: PlaybackWaiting | null) {
  if (previous?.picture && previous.picture !== next?.picture) URL.revokeObjectURL(previous.picture)
}

/** The claim whose container shows the party's video: the newest stage's, else the newest picture's. */
function presentingClaim(claims: readonly PartyVideoClaim[]): PartyVideoClaim | null {
  return claims.findLast((claim) => claim.presenter === 'stage') ?? claims.at(-1) ?? null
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
      let attached: { host: HTMLDivElement; parking: HTMLElement } | null = null
      let claims: readonly PartyVideoClaim[] = []
      // Moves the host only while a party's video plays in it; personal playback leaves the host
      // where the cinema overlay or the parking holds it.
      const placePartyVideo = () => {
        const claim = presentingClaim(claims)
        const stageShown = claims.some((entry) => entry.presenter === 'stage')
        if (attached === null || get().party === null) {
          set({ partyVideoIn: null, stageShown })
          return
        }
        const target = claim?.container ?? attached.parking
        if (attached.host.parentElement !== target) target.appendChild(attached.host)
        set({ partyVideoIn: claim?.container ?? null, stageShown })
      }
      return {
        ...initialVideoSettings(),
        commands: null,
        controlsAvailable: false,
        videoId: '',
        viewing: null,
        host: null,
        party: null,
        partyVideoIn: null,
        stageShown: false,
        cinemaAttached: false,
        presented: null,
        duration: 0,
        currentTime: 0,
        pendingSeekPosition: null,
        state: null,
        error: null,
        waiting: null,
        episodeCountdown: null,
        // The wait a Play began belongs to the video it selects; closing the presentation ends it.
        select: (videoId, viewing, options) => {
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
          replaceWaiting(selection, videoId === '' && !options?.keepWaiting ? null : state.waiting)
        },
        // The player's failure replaces its wait in the same update, so the error never shows
        // behind the waiting screen and the screen never clears before the error arrives.
        publish: (values) => {
          const state = get()
          const failed = values.state === 'error' && state.state !== 'error'
          replaceWaiting(values, failed ? null : state.waiting)
        },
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
        abandonWaiting: (startedAt) => replaceWaiting({}, abandonInputWait(get().waiting, startedAt)),
        updateWaiting: (transition) => replaceWaiting({}, transition(get().waiting)),
        attachHost: (host, parking) => {
          const attachment = { host, parking }
          attached = attachment
          set({ host: get().party === null ? host : null })
          placePartyVideo()
          return () => {
            if (attached !== attachment) return
            attached = null
            set({ host: null, partyVideoIn: null })
          }
        },
        presentParty: (party) => {
          const state = get()
          if (state.party === party) return
          const leaving = state.party !== null && party === null
          set({ party, host: party === null ? attached?.host ?? null : null })
          // Back from a party, the host returns to the parking before the cinema overlay may take it.
          if (leaving && attached !== null && attached.host.parentElement !== attached.parking) {
            attached.parking.appendChild(attached.host)
          }
          placePartyVideo()
        },
        claimPartyVideo: (presenter, container) => {
          const claim: PartyVideoClaim = { presenter, container }
          claims = [...claims, claim]
          placePartyVideo()
          return () => {
            claims = claims.filter((entry) => entry !== claim)
            placePartyVideo()
          }
        }
      }
    })
  )
)
