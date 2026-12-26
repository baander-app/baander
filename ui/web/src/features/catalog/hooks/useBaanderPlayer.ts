import { retrySubtitlePreparation } from '@/features/player/services/subtitle-preparation'
import {
  isRequestedQualityUnavailable,
  isTransientPlaybackStartFailure,
  PLAYBACK_START_TIMEOUT_MS,
  playbackFailedMessage,
  playbackStartUnavailableMessage,
  qualityUnavailableMessage,
  retryPlaybackStart
} from '@/features/player/services/playback-start'
import type { ViewingAction } from '../services/video-viewing-reporter'
import { useEffect, useRef, useCallback, useState, useMemo } from 'react'
import { isAxiosError, isCancel } from 'axios'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { apiPath } from '@/shared/api-client/api-path'
import {
  assertTimingOffset,
  initialVideoSettings,
  type VideoPresentationCommands,
  type AudioPresentation
} from './video-presentation'
import { observeSubtitleOffset } from './subtitle-offset'
import { readSubtitlePreferences, saveSeriesSubtitlePreference } from '@/features/settings/api/subtitle-preferences-api'
import { createSubtitleRenderer, subtitleTrackLabel, SubtitleRevisionError } from './subtitle-renderer'
import { useVideoPlaybackInformation } from './use-video-playback-information'
import { attachDashPlayback } from './dash-playback'
import { attachNativePlayback } from './native-playback'
import { attachHlsPlayback, type SubtitlePreference } from './hls-playback'
import type { PlaybackObservation } from '@/features/session/services/playback-execution'
import {
  DeliveryRequestQualityTier,
  type DeliveryRequest,
  type PostTranscodeSessionPosition200
} from '@/shared/api-client/gen/endpoints'
import {
  detectDestinationCapabilities,
  negotiateMediaDelivery,
  MediaCompatibilityError,
  partyNoStreamError,
  transcodeSessionLimitError,
  type DestinationCapabilities,
  type NegotiatedDelivery
} from '@/features/player/services/media-delivery'
import { getPlaybackClientRequestId } from '@/features/session/services/playback-session-coordinator'
import { registerNativeReceiver, supportsNativeAirPlay } from '@/features/session/services/native-receiver'
import { TranscodeSessionRelease } from '../services/transcode-session-release'
import {
  WAITING_SPINNER_DELAY_MS,
  type PreparationStageName,
  type WaitingChange
} from '../components/playback-waiting-text'
import {
  acceptWaitGeneration,
  acceptWaitStage,
  attachWaitPicture,
  awaitSeekAcceptance,
  beginChangeWait,
  beginStallWait,
  endWait,
  joinWait,
  waitReached,
  type PlaybackWaiting,
  type WaitingTransition,
  type PlaybackWaitingPort
} from './playback-waiting'

type QualityPreference = 'auto' | NonNullable<DeliveryRequest['qualityTier']>

function isQualityPreference(id: string): id is QualityPreference {
  return id === 'auto' || Object.hasOwn(DeliveryRequestQualityTier, id)
}

interface UseBaanderPlayerOptions {
  videoId: string
  episodeId?: string
  containerRef: React.RefObject<HTMLDivElement | null>
  autoPlay?: boolean
  coordinated?: boolean
  onTimeUpdate?: (currentTime: number, duration: number) => void
  onViewingTick?: (position: number, playing: boolean, videoId: string) => void
  onViewingAction?: (action: ViewingAction, position: number, videoId: string) => void
  onStateChange?: (state: string) => void
  onError?: (error: MediaError | null) => void
  /** The video played to its end. Called once per end, and again only after it was played again. */
  onCompleted?: () => void
  onSubtitleSelection?: (id: string, persist: boolean) => void
  canControlPresentation?: () => boolean
  /**
   * The party whose item this video plays. Its delivery, signing, playback information and
   * subtitle assets then name the party, which admits the video when the caller's own libraries
   * do not.
   */
  party?: string
  /** Where the player keeps the wait the viewer sees for the picture; without it the player keeps none. */
  waiting?: PlaybackWaitingPort
  /** The cursor and play state a start is admitted with, so the first session begins there. */
  startPosition?: number
  startPaused?: boolean
}

type VideoExecutionAction = 'play' | 'pause' | 'seek' | 'volume' | 'stop'

interface VideoExecution {
  localRecovery: {
    readonly eligible: boolean
    fence(): PlaybackObservation | null
    rearmAfterRegistration(): void
  }
  ready(signal: AbortSignal): Promise<void>
  /** Brings the player to a cursor before it is told to play or pause there. */
  prepare(
    position: number,
    playing: boolean,
    signal: AbortSignal
  ): Promise<void>
  execute(
    action: VideoExecutionAction,
    value: number | undefined,
    signal: AbortSignal
  ): Promise<PlaybackObservation>
  quiesce(signal: AbortSignal): Promise<PlaybackObservation>
  /**
   * Stops a player that was only prepared and ends the transcode session it opened, although the
   * playback session no longer names this tab. The session belongs to this tab's client identity,
   * so no other player holds it.
   */
  release(signal: AbortSignal): Promise<PlaybackObservation>
  observe(): PlaybackObservation
}

interface PlaybackSnapshot {
  url: string | null
  renditionSet: string
  jobId: string
  jobIds: string[]
  sessionId: string | null
  generation: number
  revision: number
  ready: boolean
  position: number
  status: string
  startTime: number | null
  duration: number | null
  preparationStage: PreparationStageName | null
}

interface PlaybackSeekChain {
  sessionId: string
  jobId: string
  attachment: string
  started: boolean
  generation: number | null
  remaining: number
  pendingTarget: PlaybackSeekTarget | null
}

interface PlaybackSeekTarget {
  chain: PlaybackSeekChain
  position: number
  first: boolean
}

interface SeekReconciliation {
  chain: PlaybackSeekChain
  mode: 'rebase' | 'fallback'
  minimumReadRequest: number
  intentRevision: number
  resolve: (snapshot: PlaybackSnapshot | null) => void
}

// How close to the source duration a cursor counts as standing at its end.
const SOURCE_END_TOLERANCE = 0.1
// The tail of a presentation, in seconds before its end. The last frames of a stream decode only
// once its media source has ended, so a restore into the tail first lands at the tail's start.
const SOURCE_END_APPROACH = 1
// How long the restore stays on that landing. hls.js looks for a playing fragment on a 100 ms
// tick; it needs to have seen one before it ends the media source.
const SOURCE_END_DWELL_MS = 250
// How long a step of a restore into the tail may stay pending before the restore goes on without
// it. The dwell is a matter of timing, which a hidden tab's throttled timers can stretch, and a
// presentation shorter than its tail has no landing that decodes.
const SOURCE_END_SEEK_GRACE_MS = 1000
const RECOVERY_BUFFER_SECONDS = 6
const CAPTURED_FRAME_JPEG_QUALITY = 0.85

function isTransientControlFailure(error: unknown): boolean {
  if (!isAxiosError(error) || isCancel(error)) return false
  if (error.response === undefined)
    return ['ERR_NETWORK', 'ECONNABORTED', 'ETIMEDOUT'].includes(
      error.code ?? ''
    )
  return error.response.status >= 500 && error.response.status <= 599
}

interface StatusReconciliation {
  sessionId: string
  jobId: string
  statusRevision: number
  minimumReadRequest: number
}

interface PlaybackCapability {
  expiresAt: number
  renewAt: number
}

function playbackCapability(url: string): PlaybackCapability | null {
  const value = new URL(
    url,
    window.__BAANDER_API_URL__ || window.location.origin
  ).searchParams.get('exp')
  if (value === null || !/^[0-9]+$/.test(value)) return null
  const seconds = Number(value)
  const expiresAt = (seconds + 1) * 1000
  if (
    !Number.isSafeInteger(seconds) ||
    seconds <= 0 ||
    !Number.isSafeInteger(expiresAt)
  )
    return null
  // Delivery accepts the last signed integer second. Renew before its end,
  // allowing short leases to retain most of their useful lifetime.
  return {
    expiresAt,
    renewAt:
      expiresAt - Math.min(30000, Math.max(0, expiresAt - Date.now()) / 4)
  }
}

/**
 * Draws the frame on screen to a canvas at the size it is displayed, before a presentation change
 * clears the element. Null when the element has no frame to show or the canvas refuses it.
 */
function captureDisplayedFrame(video: HTMLVideoElement): HTMLCanvasElement | null {
  const { videoWidth, videoHeight, clientWidth, clientHeight } = video
  if (
    video.readyState < HTMLMediaElement.HAVE_CURRENT_DATA ||
    !videoWidth ||
    !videoHeight ||
    !clientWidth ||
    !clientHeight
  )
    return null
  const scale = Math.min(
    1,
    (clientWidth * window.devicePixelRatio) / videoWidth,
    (clientHeight * window.devicePixelRatio) / videoHeight
  )
  const canvas = document.createElement('canvas')
  canvas.width = Math.round(videoWidth * scale)
  canvas.height = Math.round(videoHeight * scale)
  try {
    const context = canvas.getContext('2d')
    if (!context) return null
    context.drawImage(video, 0, 0, canvas.width, canvas.height)
    return canvas
  } catch {
    return null
  }
}

function supportsLocalVideoRecovery(): boolean {
  const video = document.createElement('video')
  return (
    /Linux/.test(navigator.userAgent) &&
    /(?:Chrome|Chromium)\//.test(navigator.userAgent) &&
    !/Android/.test(navigator.userAgent) &&
    'disableRemotePlayback' in video &&
    'disablePictureInPicture' in video &&
    'remote' in video
  )
}

export function useBaanderPlayer({
  videoId,
  episodeId,
  containerRef,
  autoPlay = false,
  coordinated = false,
  onTimeUpdate,
  onViewingTick,
  onViewingAction,
  onStateChange,
  onError,
  onCompleted,
  onSubtitleSelection,
  canControlPresentation,
  waiting,
  party,
  startPosition,
  startPaused
}: UseBaanderPlayerOptions) {
  const information = useVideoPlaybackInformation(videoId, party)
  const informationRef = useRef(information.data)
  useEffect(() => {
    informationRef.current = information.data
  }, [information.data])
  // Subtitle choices are kept per series, and the episodes of one file are of one series, so the
  // player goes on from one to the next and only names the episode that plays now.
  const episode = useRef(episodeId)
  useEffect(() => {
    episode.current = episodeId
  }, [episodeId])
  const hasEpisode = episodeId !== undefined
  const recoveryFenced = useRef(false)
  const [recoverySupported] = useState(supportsLocalVideoRecovery)
  const executionRef = useRef<VideoExecution | null>(null)
  const videoRef = useRef<HTMLVideoElement | null>(null)
  const cleanupRef = useRef<(() => void) | null>(null)
  const playRef = useRef<(() => void) | null>(null)
  const pauseRef = useRef<(() => void) | null>(null)
  const seekRef = useRef<((time: number) => void) | null>(null)
  const callbacks = useRef({
    onTimeUpdate,
    onViewingTick,
    onViewingAction,
    onStateChange,
    onError,
    onCompleted,
    onSubtitleSelection,
    canControlPresentation,
    waiting
  })
  useEffect(() => {
    callbacks.current = {
      onTimeUpdate,
      onViewingTick,
      onViewingAction,
      onStateChange,
      onError,
      onCompleted,
      onSubtitleSelection,
      canControlPresentation,
      waiting
    }
  }, [
    onTimeUpdate,
    onViewingTick,
    onViewingAction,
    onStateChange,
    onError,
    onCompleted,
    onSubtitleSelection,
    canControlPresentation,
    waiting
  ])
  const startIntentRef = useRef<{ position: number; paused: boolean } | null>(null)
  useEffect(() => {
    startIntentRef.current = startPosition === undefined
      ? null
      : { position: startPosition, paused: startPaused ?? false }
  }, [startPosition, startPaused])
  const hydrateSubtitlesRef = useRef<(() => Promise<void>) | null>(null)
  const subtitleCommandRef = useRef<((
    id: string,
    persist: boolean,
    rendererSupported?: boolean,
    offsetMs?: number,
    signal?: AbortSignal,
    expectedRevision?: string
  ) => Promise<void>) | null>(null)
  const presentationRef = useRef<VideoPresentationCommands | null>(null)
  const [settings, setSettings] = useState(initialVideoSettings)
  const [state, setState] = useState<string | null>(null)
  const [error, setError] = useState<string | null>(null)
  // A player whose video changed or went away reports nothing of the old one, so a failure cannot
  // show again while a replacement mounts.
  const [reportedVideo, setReportedVideo] = useState(videoId)
  if (reportedVideo !== videoId) {
    setReportedVideo(videoId)
    setState(null)
    setError(null)
  }
  const [duration, setDuration] = useState(0)
  const [currentTime, setCurrentTime] = useState(0)
  const [pendingSeekPosition, setPendingSeekPosition] = useState<number | null>(
    null
  )

  useEffect(() => {
    const container = containerRef.current
    if (!container || !videoId) return
    setError(null)
    setSettings(initialVideoSettings())
    setDuration(0)
    setCurrentTime(0)
    setPendingSeekPosition(null)
    const video = document.createElement('video')
    video.style.width = '100%'
    video.style.height = '100%'
    video.controls = !coordinated
    if (coordinated) {
      if (!supportsNativeAirPlay()) {
        video.disableRemotePlayback = true
        video.setAttribute('x-webkit-airplay', 'deny')
        video.setAttribute('controlsList', 'noremoteplayback')
      }
      video.disablePictureInPicture = true
    }
    container.appendChild(video)
    videoRef.current = video
    const unregisterNativeReceiver = registerNativeReceiver('video', video)
    const abort = new AbortController()
    let clientRequestId: Promise<string> | null = null
    let delivery: NegotiatedDelivery | null = null
    let requestRevision = 0
    let appliedRequest = 0
    let snapshot: PlaybackSnapshot | null = null
    let loadedIdentity: string | null = null
    let loadedSet: string | null = null
    // Sessions that expired are replaced; the cursor and status to continue with wait here for the
    // new session. Until the new session has answered a second signing or accepted a seek it is
    // unproven, and its loss is an error, so sessions that are gone at once cannot loop.
    let restart: {
      position: number
      paused: boolean
    } | null = null
    // The cursor and play state a prepared Play named before its session existed.
    let preparedStart: { position: number; paused: boolean } | null = null
    let restartUnproven = false
    let subtitlePreference: SubtitlePreference | undefined
    let subtitleRendererSupported = true
    let subtitleTimingOffset = 0
    let subtitleSourceRevision: string | undefined
    let acceptedSubtitle = {
      preference: undefined as SubtitlePreference | undefined,
      rendererSupported: true,
      offsetMs: 0,
      revision: undefined as string | undefined
    }
    let subtitleFailureRevision = 0
    let subtitleFallback: Promise<void> | null = null
    let subtitleRequestSignal = abort.signal
    const rememberSubtitle = () => {
      acceptedSubtitle = {
        preference: subtitlePreference,
        rendererSupported: subtitleRendererSupported,
        offsetMs: subtitleTimingOffset,
        revision: subtitleSourceRevision
      }
    }
    let subtitleVersion = 0
    let subtitleSelectionRevision = 0
    let subtitleInventoryIdentity: string | null = null
    let subtitleSaves: Promise<void> = Promise.resolve()
    let subtitlesPrepared: Promise<void> | null = null
    let subtitlePreparationSignal: AbortSignal | null = null
    let subtitlePreparationReady = false
    // A party member may watch a video outside their own libraries, where they keep no subtitle
    // preference for it: the server refuses the read, and the video starts with subtitles off.
    const readPreferences = (signal: AbortSignal) => {
      const read = readSubtitlePreferences({ videoId, episodeId: episode.current }, signal)
      return party === undefined
        ? read
        : read.catch((error: unknown) => {
            if (signal.aborted) throw error
            return {
              version: 0,
              choice: null,
              effectiveTrackKey: null,
              source: 'source' as const
            }
          })
    }
    const prepareSubtitles = (signal: AbortSignal) => {
      if (subtitlesPrepared && (subtitlePreparationReady || !subtitlePreparationSignal?.aborted)) return subtitlesPrepared
      subtitlePreparationSignal = signal
      subtitlePreparationReady = false
      const pending = readPreferences(signal).then((preferences) => {
        signal.throwIfAborted()
        if (subtitlesPrepared === pending) subtitlePreparationReady = true
        subtitleVersion = preferences.version
        if (subtitlePreference === undefined) {
          subtitlePreference = preferences.effectiveTrackKey ?? 'off'
          rememberSubtitle()
          setSettings((current) => ({ ...current, subtitle: subtitlePreference! }))
          callbacks.current.onSubtitleSelection?.(subtitlePreference, false)
        }
      }).catch((error: unknown) => {
        if (subtitlesPrepared === pending) subtitlesPrepared = null
        throw error
      })
      subtitlesPrepared = pending
      return pending
    }
    const partyCapabilities = (capabilities: DestinationCapabilities): DestinationCapabilities =>
      party === undefined ? capabilities : { ...capabilities, party }
    const subtitleFields = () => ({
      selectedSubtitleKey: subtitlePreference === 'off' ? null : subtitlePreference,
      subtitleRendererSupported,
      subtitleOffsetMs: subtitleTimingOffset,
      ...(subtitleSourceRevision ? { selectedSubtitleRevision: subtitleSourceRevision } : {})
    })
    const subtitleRenderer = createSubtitleRenderer(video, (error) => {
      if (abort.signal.aborted || subtitleRequestSignal.aborted) return
      if (subtitleRendererSupported && subtitlePreference && subtitlePreference !== 'off') {
        subtitleFailureRevision++
        subtitleRendererSupported = false
        subtitleRenderer.clear()
        subtitleFallback = changePresentation({}, subtitleRequestSignal, subtitleSelectionRevision)
        subtitleFallback.catch((failure: unknown) => {
          if (failure instanceof DOMException && failure.name === 'AbortError') return
          setError(failure instanceof Error ? failure.message : String(failure))
        })
      } else setError(error instanceof Error ? error.message : 'Subtitle rendering failed.')
    }, (key) => {
      if (callbacks.current.onSubtitleSelection) {
        callbacks.current.onSubtitleSelection(key, true)
        return
      }
      subtitleCommandRef.current?.(key, true).catch((error: unknown) => setError(String(error)))
    }, party, (subtitlePreparing) => setSettings((current) => ({ ...current, subtitlePreparing })))
    let qualityPreference: QualityPreference = 'auto'
    let audioSelection: AudioPresentation = {
      audioStreamIndex: null,
      audioOffsetMs: 0
    }
    let presentationRevision = 0
    let presentationMutations: Promise<void> = Promise.resolve()
    let retryPresentationRecovery: (() => Promise<void>) | null = null
    let pendingPresentationMutations = 0
    let presentationQuiescing = false
    let presentationCancellationError: unknown = null
    let presentationSessionId: string | null = null
    let stopping = false
    let pendingRefreshes = 0
    // Initial refreshes in flight: each may be retrying a start, and a tab runs one start at a time.
    let startingRefreshes = 0
    let recoveringPresentation = false
    let presentationRestore: {
      position: number
      paused: boolean
    } | null = null
    let acceptedAudio = audioSelection
    let acceptedQuality: QualityPreference = qualityPreference
    let requestedPresentation: AudioPresentation & { quality: QualityPreference } = {
      ...audioSelection,
      quality: qualityPreference
    }
    let attachmentControls: {
      setQuality(id: string): void
      refreshSubtitles(): void
      releaseSubtitles?(): void
    } | null = null
    const subtitleOffset = observeSubtitleOffset(video)
    let pendingLoad: {
      identity: string
      position: number
    } | null = null
    let reloadCursor: number | null = null
    let localStatus: 'running' | 'paused' | null = null
    let localStatusOwner: {
      sessionId: string
      jobId: string
    } | null = null
    let localStatusRevision = 0
    let deferredStatusRevision: number | null = null
    let statusReconciliation: StatusReconciliation | null = null
    let playbackStarted = autoPlay
    let preparingPlayback = 0
    let executionPermitted =
      !recoveryFenced.current && (!coordinated || autoPlay)
    let executionEpoch = 0
    let nativePlayRevision = 0
    let nativePlayPending = false
    // `paused` as the element's last event, or this player's own call, left it. The element changes
    // `paused` at once and fires the event in a later task.
    let settledPaused = video.paused
    let nativePlay: Promise<void> = Promise.resolve()
    let nativePlayError: unknown = null
    let controlError: unknown = null
    let controls = Promise.resolve()
    let pendingControls = 0
    let progressPosition: number | null = null
    let mediaStart = 0
    let restoredPosition: number | null = null
    let seekChain: PlaybackSeekChain | null = null
    let seekReconciliation: SeekReconciliation | null = null
    let seekIntentRevision = 0
    let canonicalSeekRecovery: number | null = null
    let sourceSeekPosition: number | null = null
    let sourceDuration = 0
    let restoredSourceEnd: number | null = null
    let sourceEndSeek: {
      attachment: number
      since: number
      landedAt: number | null
      endSoughtAt: number | null
    } | null = null
    let settledWhileSeeking = false
    let disposeAttachment: (() => void) | null = null
    let attachmentRevision = 0
    let retiringPlayback: {
      attachment: number
      suppressPause: boolean
    } | null = null
    let attachmentReady = false
    let attachmentRestored = false
    let waitingForRecoveryBuffer = false
    let attachedCapability: PlaybackCapability | null = null
    let recoveryPosition: number | null = null
    let terminal = false
    let terminalError: Error | null = null
    let observedDeliveryInterruption = false
    let completion: {
      sessionId: string
      jobId: string
      generation: number
    } | null = null
    let endReported = false
    const completed = () =>
      completion !== null &&
      snapshot !== null &&
      completion.sessionId === snapshot.sessionId &&
      completion.jobId === snapshot.jobId &&
      completion.generation === snapshot.generation &&
      (snapshot.status === 'running' || snapshot.status === 'paused')
    const playbackPosition = () =>
      restoredSourceEnd !== null &&
      Math.abs(video.currentTime - restoredSourceEnd) <= 0.1
        ? sourceDuration
        : mediaStart + video.currentTime
    // Where playback is headed: a seek in flight, then the cursor kept while a failed attachment
    // is replaced, then a restore in flight, then the native clock.
    const cursor = () =>
      sourceSeekPosition ??
      recoveryPosition ??
      (pendingLoad
        ? mediaStart + pendingLoad.position
        : (presentationRestore?.position ?? playbackPosition()))
    const atSourceEnd = (position: number) =>
      sourceDuration > 0 && position >= sourceDuration - SOURCE_END_TOLERANCE
    const clearSourceSeek = () => {
      sourceSeekPosition = null
      setPendingSeekPosition(null)
    }
    const active = () => !abort.signal.aborted && videoRef.current === video
    // The request of the wait for the picture this player holds; null while it holds none.
    let heldWait: number | null = null
    // The request a frame callback is registered for.
    let framedWait: number | null = null
    let stallTimer: number | null = null
    // The playhead where the element ran dry; null while it plays.
    let stalledAt: number | null = null
    const updateWaiting = (transition: WaitingTransition) => {
      const port = callbacks.current.waiting
      if (!port) return null
      port.update(transition)
      return port.read()
    }
    const holdWait = (wait: PlaybackWaiting | null) => {
      heldWait = wait?.joined ? wait.request : null
    }
    const joinWaiting = (cause: 'skip' | 'start', target: number | null) => {
      holdWait(
        updateWaiting((current) =>
          joinWait(current, cause, target, performance.now())
        )
      )
    }
    const endWaiting = (request = heldWait) => {
      updateWaiting((current) => endWait(current, request))
    }
    // A replaced session attaches new media at the kept cursor and numbers its own generations, so
    // the held wait accepts whichever one the new session reports, as a start does.
    const rebaseWaitOnReplacement = () => {
      updateWaiting((current) => acceptWaitGeneration(current, heldWait, 0))
    }
    const endStall = () => {
      stalledAt = null
      if (stallTimer !== null) window.clearTimeout(stallTimer)
      stallTimer = null
      updateWaiting((current) =>
        current?.cause === 'stall' ? endWait(current, heldWait) : current
      )
    }
    // The held wait ends once its target is on screen: the first frame the element presents
    // there, or the decoded frame of an element that stands still or reports no frames.
    const settleWaiting = () => {
      const request = heldWait
      if (
        request === null ||
        !active() ||
        terminal ||
        !snapshot ||
        !attachmentReady ||
        !attachmentRestored ||
        pendingLoad ||
        seekChain ||
        sourceSeekPosition !== null ||
        (video.seeking && !settledWhileSeeking) ||
        loadedIdentity !==
          `${snapshot.jobId}:${snapshot.generation}:${snapshot.renditionSet}` ||
        !waitReached(
          callbacks.current.waiting?.read() ?? null,
          request,
          snapshot.generation
        )
      )
        return
      if (video.paused || !('requestVideoFrameCallback' in video)) {
        if (video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA)
          endWaiting(request)
        return
      }
      if (framedWait === request) return
      framedWait = request
      video.requestVideoFrameCallback(() => {
        if (framedWait === request) framedWait = null
        endWaiting(request)
      })
    }
    const beginChangeWaiting = (change: WaitingChange | undefined, position: number) => {
      if (!callbacks.current.waiting) return null
      const frame = captureDisplayedFrame(video)
      holdWait(
        updateWaiting((current) =>
          beginChangeWait(current, change, position, performance.now())
        )
      )
      const request = heldWait
      const keep = (blob: Blob | null) => {
        if (!blob) return
        const picture = URL.createObjectURL(blob)
        updateWaiting((current) => attachWaitPicture(current, request, picture))
        if (callbacks.current.waiting?.read()?.picture !== picture)
          URL.revokeObjectURL(picture)
      }
      try {
        frame?.toBlob(keep, 'image/jpeg', CAPTURED_FRAME_JPEG_QUALITY)
      } catch {
        // A canvas holding media from another origin cannot be encoded; the wait shows no frame.
      }
      return request
    }
    // The quality menu offers the source quality only where this destination plays it. A decision
    // that ended before judging it, such as for an unavailable track, keeps the last answer.
    const rememberSourceQuality = (decision: NegotiatedDelivery) => {
      const { sourceQualityAvailable } = decision
      if (!active() || sourceQualityAvailable === undefined) return
      setSettings((current) =>
        current.sourceQualityAvailable === sourceQualityAvailable
          ? current
          : { ...current, sourceQualityAvailable }
      )
    }
    const viewingTick = () => {
      if (!active()) return
      const playing = !terminal && !video.paused && !video.seeking && !pendingLoad &&
        attachmentReady && attachmentRestored && !completed() && video.readyState >= 3
      callbacks.current.onViewingTick?.(playbackPosition(), playing, videoId)
    }
    const viewingAction = (action: ViewingAction, position = cursor()) => {
      if (active() && preparingPlayback === 0) {
        callbacks.current.onViewingAction?.(action, position, videoId)
      }
    }
    const changeState = (next: string) => {
      if (!active() || (terminal && next !== 'error')) return
      setState(next)
      callbacks.current.onStateChange?.(next)
      if (next === 'ended') endWaiting()
    }
    const releaseAttachment = () => {
      pendingLoad = null
      reloadCursor = null
      restoredPosition = null
      restoredSourceEnd = null
      sourceEndSeek = null
      settledWhileSeeking = false
      attachmentReady = false
      attachmentRestored = false
      waitingForRecoveryBuffer = false
      retiringPlayback = null
      subtitleRenderer.detach()
      disposeAttachment?.()
      settledPaused = video.paused
      attachmentControls = null
      attachmentRevision++
      disposeAttachment = null
    }
    const cancelSeekReconciliation = () => {
      const pending = seekReconciliation
      seekReconciliation = null
      pending?.resolve(null)
    }
    const fail = (terminalFailure = true) => {
      if (!active() || terminal) return
      terminal = terminalFailure
      completion = null
      statusReconciliation = null
      cancelSeekReconciliation()
      canonicalSeekRecovery = null
      recoveryPosition = null
      clearSourceSeek()
      seekChain = null
      releaseAttachment()
      // A refused control names its failure through the command that sent it.
      if (terminalFailure && terminalError === null) setError(playbackFailedMessage())
      changeState('error')
      callbacks.current.onError?.(video.error)
    }
    const nativeFailure = () =>
      video.error?.code === 2 ? ('network' as const) : undefined
    // A seek the session accepted into a newer generation retires the attached media at once,
    // before the read that names the new generation lands.
    const retiredBySeek = (chain: PlaybackSeekChain) =>
      chain.generation !== null &&
      !loadedIdentity?.startsWith(`${chain.jobId}:${chain.generation}:`)
    const failAttachment = (failure?: 'network') => {
      if (!active() || terminal || recoveryPosition !== null) return
      // Retiring media can fail before its replacement seek is acknowledged, or after it was
      // accepted and before the new generation is read. Keep the submitted controls and latest
      // target owned until they settle.
      if (
        seekReconciliation ||
        (seekChain?.started &&
          (seekChain.remaining > 0 || retiredBySeek(seekChain))) ||
        (snapshot &&
          loadedIdentity &&
          !loadedIdentity.startsWith(
            `${snapshot.jobId}:${snapshot.generation}:`
          ))
      ) {
        releaseAttachment()
        changeState('preparing')
      } else if (
        failure === 'network' &&
        attachedCapability &&
        (observedDeliveryInterruption ||
          Date.now() >= attachedCapability.expiresAt)
      ) {
        recoveryPosition = pendingLoad
          ? mediaStart + pendingLoad.position
          : playbackPosition()
        releaseAttachment()
        changeState('preparing')
      } else fail()
    }
    const hasRecoveryRunway = () => {
      if (!attachmentRestored) return false
      const position = video.currentTime
      const required = Math.min(
        RECOVERY_BUFFER_SECONDS,
        Math.max(0, sourceDuration - mediaStart - position)
      )
      if (required <= SOURCE_END_TOLERANCE) return true
      for (let index = 0; index < video.buffered.length; index++) {
        if (
          video.buffered.start(index) <= position + 0.05 &&
          video.buffered.end(index) >= position + required - 0.05
        ) return true
      }
      return false
    }
    const pauseVideo = () => {
      video.pause()
      settledPaused = video.paused
    }
    const playVideo = () => {
      if (
        recoveryFenced.current ||
        (coordinated && !executionPermitted) ||
        terminal ||
        retiringPlayback?.attachment === attachmentRevision
      )
        return
      if (!attachmentReady) {
        playbackStarted = true
        return
      }
      if (waitingForRecoveryBuffer && !hasRecoveryRunway()) return
      waitingForRecoveryBuffer = false
      const revision = attachmentRevision
      const epoch = executionEpoch
      const playRevision = ++nativePlayRevision
      nativePlayPending = true
      const started = video.play()
      settledPaused = video.paused
      nativePlay = started
        .then(() => {
          if (
            !active() ||
            epoch !== executionEpoch ||
            revision !== attachmentRevision ||
            !playbackStarted
          )
            pauseVideo()
        })
        .catch((error) => {
          // A pause() or a new load rejects a pending play() with an AbortError; neither is a
          // media failure, and the next applyPlayback plays again if the session still runs.
          if (error instanceof DOMException && error.name === 'AbortError') return
          if (epoch === executionEpoch) {
            nativePlayError = error
            if (revision === attachmentRevision) failAttachment()
          }
        })
        .finally(() => {
          if (playRevision === nativePlayRevision) nativePlayPending = false
        })
    }
    const desiredStatus = () =>
      snapshot?.sessionId === null
        ? playbackStarted
          ? 'running'
          : 'paused'
        : (localStatus ?? snapshot?.status)
    const canControlStatus = () =>
      Boolean(snapshot?.sessionId) &&
      (snapshot?.ready ||
        (localStatus !== null &&
          localStatusOwner?.sessionId === snapshot?.sessionId &&
          localStatusOwner?.jobId === snapshot?.jobId))
    const applyPlayback = () => {
      if (!active() || terminal) return
      if (
        recoveryFenced.current ||
        (coordinated && !executionPermitted) ||
        completed() ||
        retiringPlayback?.attachment === attachmentRevision
      ) {
        pauseVideo()
        return
      }
      // The user just used the element's own control, such as a media key. The handler of the
      // event that is on its way takes it to the session; applying the old intent would undo it.
      if (video.paused !== settledPaused) return
      if (!playbackStarted || desiredStatus() !== 'running') pauseVideo()
      else if (video.paused) playVideo()
    }

    const refresh = async (initial = false, presentation?: number, requestSignal = abort.signal) => {
      if (!initial) return signPlayback(false, presentation, requestSignal)
      startingRefreshes++
      try {
        return await signPlayback(true, presentation, requestSignal)
      } finally {
        startingRefreshes--
      }
    }
    const signPlayback = async (initial: boolean, presentation: number | undefined, requestSignal: AbortSignal) => {
      requestSignal.throwIfAborted()
      if (informationRef.current?.subtitleTracks.length) await prepareSubtitles(abort.signal)
      if (!active() || terminal || recoveryFenced.current || stopping) return
      if (!initial && snapshot === null) return
      const revision = ++requestRevision
      const selectedRevision = subtitleSelectionRevision
      const superseded = () =>
        !active() ||
        requestSignal.aborted ||
        terminal ||
        stopping ||
        revision < appliedRequest ||
        selectedRevision !== subtitleSelectionRevision ||
        (presentation !== undefined && presentation !== presentationRevision)
      const rememberSession = (sessionId: string | null | undefined) => {
        if (active() && revision >= appliedRequest && sessionId) {
          presentationSessionId = sessionId
        }
      }
      pendingRefreshes++
      let starting = false
      let qualityRefused = false
      const startRequest: { current: { position: number; paused: boolean } | null } = { current: null }
      try {
        const requestId = await (clientRequestId ??= getPlaybackClientRequestId(
          abort.signal
        ))
        if (!active() || terminal || recoveryFenced.current || stopping) return
        const producerless =
          delivery?.kind === 'original' || delivery?.kind === 'cached'
        if (
          !delivery ||
          (producerless &&
            (recoveryPosition !== null ||
              (attachedCapability && Date.now() >= attachedCapability.renewAt)))
        ) {
          const capabilities = await detectDestinationCapabilities(
            video,
            'video'
          )
          if (stopping) return
          if (active()) {
            setSettings((current) => {
              if (
                current.qualityLimits.maxWidth === capabilities.maxWidth &&
                current.qualityLimits.maxHeight === capabilities.maxHeight
              ) {
                return current
              }
              return {
                ...current,
                qualityLimits: {
                  maxWidth: capabilities.maxWidth,
                  maxHeight: capabilities.maxHeight
                }
              }
            })
          }
          const decision = await negotiateMediaDelivery(
            {
              kind: 'video',
              id: videoId,
              capabilities: partyCapabilities(capabilities),
              requestId,
              ...audioSelection,
              ...subtitleFields(),
              ...(qualityPreference === 'auto'
                ? {}
                : { qualityTier: qualityPreference })
            },
            requestSignal,
            () => !superseded()
          )
          if (decision.kind === 'copy') rememberSession(decision.sessionId)
          if (superseded()) return
          delivery = decision
          rememberSourceQuality(decision)
        }
        if (delivery.kind === 'incompatible') {
          qualityRefused = delivery.reason === 'requested_quality_unavailable'
          throw new MediaCompatibilityError(delivery.reason)
        }
        // A start begun while this one signs resets the shared delivery until its own negotiation
        // answers; this request attaches the delivery it signed.
        const requestDelivery = delivery
        let data: PlaybackSnapshot
        if (requestDelivery.kind === 'original' || requestDelivery.kind === 'cached') {
          data = {
            url: requestDelivery.url,
            renditionSet: requestDelivery.url,
            jobId: `delivery:${videoId}`,
            jobIds: [],
            sessionId: null,
            generation: 0,
            revision: 0,
            ready: true,
            position: restart?.position ?? (snapshot ? playbackPosition() : 0),
            status: playbackStarted ? 'running' : 'paused',
            startTime: 0,
            duration: sourceDuration || video.duration || 0,
            preparationStage: null
          }
        } else {
          starting =
            requestDelivery.kind === 'encoded' &&
            (initial || snapshot === null || snapshot.sessionId === null)
          const observeStage = (stage: PreparationStageName | null) => {
            if (!superseded())
              updateWaiting((current) => acceptWaitStage(current, heldWait, stage, null))
          }
          const sign = () => {
            const startIntent = starting
              ? (restart ?? preparedStart ?? startIntentRef.current)
              : null
            if (starting) startRequest.current = startIntent
            return retrySubtitlePreparation(() => AXIOS_INSTANCE.post<PlaybackSnapshot>(
              '/api/stream/sign',
              {
                path: requestDelivery.selection?.transport === 'dash'
                  ? apiPath`/api/transcode/${videoId}/manifest.mpd`
                  : apiPath`/api/transcode/${videoId}/master.m3u8`,
                requestId,
                ...(party === undefined ? {} : { party }),
                ...audioSelection,
                selectedSubtitleKey: subtitleRendererSupported ? null : (subtitlePreference === 'off' ? null : subtitlePreference),
                subtitleOffsetMs: subtitleTimingOffset,
                ...(subtitleSourceRevision ? { selectedSubtitleRevision: subtitleSourceRevision } : {}),
                ...(qualityPreference === 'auto'
                  ? {}
                  : { qualityTier: qualityPreference }),
                ...(starting
                  ? startIntent
                    ? {
                        position: startIntent.position,
                        status: startIntent.paused ? 'paused' : 'running'
                      }
                    : {}
                  : {
                      refresh: true,
                      jobIds:
                        snapshot && snapshot.sessionId !== null
                          ? snapshot.jobIds
                          : [requestDelivery.jobId!],
                      // An attached rendition stays in the signed set on a smaller lead than one that has to join.
                      ...(disposeAttachment !== null && loadedSet
                        ? { attachedSet: loadedSet }
                        : {})
                    })
              },
              // A start waits on the server for media workers to accept it; a refresh only reads.
              { signal: requestSignal, timeout: starting ? PLAYBACK_START_TIMEOUT_MS : 5000 }
            ), requestSignal, () => !superseded(), observeStage)
          }
          // A fenced tab stops trying; rearming it after registration starts again.
          const result = starting
            ? await retryPlaybackStart(
                sign,
                requestSignal,
                () => !superseded() && !recoveryFenced.current,
                observeStage
              )
            : await sign()
          data = result.data
          if (starting) preparedStart = null
        }
        rememberSession(data.sessionId)
        if (superseded()) return
        const requestedStart = startRequest.current
        const appliedStart = starting && requestedStart !== null &&
          data.status === (requestedStart.paused ? 'paused' : 'running') &&
          Math.abs(data.position - requestedStart.position) < 0.001
        const previous = snapshot
        // A later response cannot move an attached job backwards in durable state.
        if (
          previous?.jobId === data.jobId &&
          (data.generation < previous.generation ||
            data.revision < previous.revision)
        )
          return
        updateWaiting((current) =>
          acceptWaitStage(current, heldWait, data.preparationStage ?? null, data.generation)
        )
        // A session that answers a signing after its first one is held: a later expiry is a new one.
        if (previous?.sessionId && previous.sessionId === data.sessionId)
          restartUnproven = false
        const identity = `${data.jobId}:${data.generation}:${data.renditionSet}`
        const seekRead = seekReconciliation
        if (
          seekRead &&
          (data.sessionId !== seekRead.chain.sessionId ||
            data.jobId !== seekRead.chain.jobId ||
            (data.status !== 'running' && data.status !== 'paused'))
        ) {
          cancelSeekReconciliation()
          seekChain = null
          canonicalSeekRecovery = null
          clearSourceSeek()
          rebaseWaitOnReplacement()
        }
        const settlesSeek =
          seekRead !== null &&
          seekReconciliation === seekRead &&
          revision >= seekRead.minimumReadRequest
        if (data.status === 'cancelled') {
          seekChain = null
          canonicalSeekRecovery = null
        }
        if (seekChain) {
          // Only this seek's acknowledgement can carry pending intent forward.
          // Even a refresh started before the seek must leave its source attached.
          if (
            seekChain.sessionId !== data.sessionId ||
            seekChain.jobId !== data.jobId
          ) {
            seekChain = null
            rebaseWaitOnReplacement()
          } else if (seekChain.started && seekChain.remaining > 0 && !settlesSeek)
            return
          else if (seekChain.started && !settlesSeek) seekChain = null
          else if (
            !seekChain.started &&
            seekChain.generation !== null &&
            seekChain.attachment !== identity
          )
            seekChain = null
        }
        const recoverAcceptedSeek =
          recoveryPosition !== null && sourceSeekPosition !== null && !seekChain
        // Let an active native seek finish before replacing its source to add
        // renditions. Committed execution changes still apply immediately.
        if (
          data.status !== 'cancelled' &&
          previous?.jobId === data.jobId &&
          previous.generation === data.generation &&
          previous.revision === data.revision &&
          identity !== loadedIdentity &&
          loadedIdentity?.startsWith(`${data.jobId}:${data.generation}:`) &&
          !settlesSeek &&
          canonicalSeekRecovery === null &&
          ((sourceSeekPosition !== null && !recoverAcceptedSeek) ||
            pendingLoad ||
            video.seeking)
        )
          return
        const ownerChanged =
          previous !== null &&
          (previous.jobId !== data.jobId ||
            previous.sessionId !== data.sessionId)
        appliedRequest = revision
        const resumed = restart
        restart = null
        // A delivery without a session has none that could end again: nothing is left to prove.
        if (resumed && !data.sessionId) restartUnproven = false
        const transferredCursor = !data.sessionId
          ? null
          : resumed
            ? resumed.position
            : previous?.sessionId === null
              ? playbackPosition()
              : null
        snapshot = data
        if (transferredCursor !== null && transferredCursor > 0 &&
          !(appliedStart && Math.abs(data.position - transferredCursor) < 0.001)) {
          sourceSeekPosition = transferredCursor
          setPendingSeekPosition(transferredCursor)
          enqueueSeek(transferredCursor)
          // A start cannot carry a status: the new session runs until it is told to pause. The
          // pause follows the seek, so the session ends paused at the kept cursor.
          if (resumed?.paused) control('pause', transferredCursor)
          return
        }
        if (resumed?.paused && data.sessionId && !appliedStart) control('pause', 0)
        if (!completed()) completion = null
        if (
          data.duration !== null &&
          Number.isFinite(data.duration) &&
          data.duration > 0
        ) {
          sourceDuration = data.duration
          setDuration(data.duration)
        }
        if (settlesSeek && seekRead) {
          seekReconciliation = null
          seekRead.resolve(data)
          return
        }
        let reconciledStatus = false
        const reconciliation = statusReconciliation
        if (reconciliation) {
          if (
            data.sessionId !== reconciliation.sessionId ||
            data.jobId !== reconciliation.jobId ||
            reconciliation.statusRevision !== localStatusRevision ||
            data.status === 'cancelled'
          ) {
            statusReconciliation = null
            if (reconciliation.statusRevision === localStatusRevision)
              localStatus = null
          } else if (
            revision >= reconciliation.minimumReadRequest &&
            (data.status === 'running' || data.status === 'paused')
          ) {
            statusReconciliation = null
            if (data.status === 'running') playbackStarted = true
            reconciledStatus = true
          }
        }
        const settledStatus =
          reconciledStatus ||
          (!seekChain && deferredStatusRevision === localStatusRevision)
        if (settledStatus) {
          localStatus = null
          deferredStatusRevision = null
        }
        if (completed()) return
        // Preparing snapshots can already describe the next generation. Its
        // cursor must be compared with the attached execution, whose native
        // clock may have reset after its retired resources became unreadable.
        const executionChanged = !loadedIdentity?.startsWith(
          `${data.jobId}:${data.generation}:`
        )
        if (
          identity !== loadedIdentity &&
          (executionChanged ||
            reloadCursor !== null ||
            previous?.position !== data.position)
        ) {
          reloadCursor = data.position
        }
        if (
          data.ready === false &&
          !executionChanged &&
          disposeAttachment !== null &&
          attachmentReady &&
          attachmentRestored &&
          pendingLoad === null &&
          (data.status === 'running' || data.status === 'paused')
        ) {
          observedDeliveryInterruption = true
        }
        if (
          !data.ready ||
          data.url === null ||
          data.startTime === null ||
          data.duration === null
        ) {
          pendingLoad = null
          if (data.status === 'cancelled') {
            clearSourceSeek()
            pauseVideo()
            video.src = ''
            changeState('ended')
            return
          }
          if (reconciledStatus || desiredStatus() !== 'running') applyPlayback()
          changeState('preparing')
          return
        }
        const restoringSeek =
          canonicalSeekRecovery === seekIntentRevision && !seekChain
        const capability = playbackCapability(data.url)
        const newerCapability =
          attachedCapability !== null &&
          capability !== null &&
          capability.expiresAt > attachedCapability.expiresAt &&
          capability.expiresAt > Date.now()
        // Recovery of the attached execution needs renewed authority even when
        // newly published renditions would otherwise replace its identity.
        if (recoveryPosition !== null && !executionChanged && !newerCapability)
          return
        const renewCapability =
          identity === loadedIdentity &&
          newerCapability &&
          attachedCapability !== null &&
          (recoveryPosition !== null ||
            Date.now() >= attachedCapability.renewAt) &&
          !seekChain &&
          (sourceSeekPosition === null || recoverAcceptedSeek) &&
          !pendingLoad &&
          !video.seeking
        if (
          ownerChanged ||
          identity !== loadedIdentity ||
          renewCapability ||
          (restoringSeek && disposeAttachment === null)
        ) {
          const preserveAttachedPosition =
            renewCapability || (recoveryPosition !== null && !executionChanged)
          // An acknowledged seek submitted after release owns the replacement
          // cursor; its response fence keeps older polling intent out.
          const renewalPosition = recoverAcceptedSeek
            ? data.position
            : (recoveryPosition ?? playbackPosition())
          recoveryPosition = null
          attachedCapability = capability
          observedDeliveryInterruption = false
          restoredSourceEnd = null
          progressPosition = data.position
          const attachedPosition =
            mediaStart + (pendingLoad?.position ?? video.currentTime)
          const position = restoringSeek
            ? data.position
            : preserveAttachedPosition
              ? renewalPosition
              : (reloadCursor ?? Math.max(data.position, attachedPosition))
          mediaStart = data.startTime
          setDuration(data.duration)
          attachmentRestored = false
          waitingForRecoveryBuffer = requestDelivery.kind === 'encoded' && executionChanged && position > 0
            && data.duration - position >= SOURCE_END_APPROACH
          pendingLoad = {
            identity,
            position: Math.max(0, position - mediaStart)
          }
          loadedIdentity = identity
          // Without a session the set is the delivery's URL, which is no rendition set to sign.
          loadedSet = data.sessionId ? data.renditionSet : null
          sourceEndSeek = null
          settledWhileSeeking = false
          retiringPlayback = null
          attachmentReady = false
          subtitleRenderer.detach()
          disposeAttachment?.()
          const attachment = ++attachmentRevision
          // A restore into the tail lands before its target first. Playback waits for the restore
          // to settle: the landing is a step on the way, not a place to play from.
          if (tailLanding(pendingLoad.position) !== null)
            retiringPlayback = { attachment, suppressPause: false }
          video.removeAttribute('src')
          video.load()
          settledPaused = video.paused
          disposeAttachment = (
            requestDelivery.kind === 'original' || requestDelivery.selection?.transport === 'file'
              ? attachNativePlayback
              : requestDelivery.selection?.transport === 'dash'
                ? attachDashPlayback
                : attachHlsPlayback
          )({
            video,
            url: new URL(
              data.url,
              window.__BAANDER_API_URL__ || window.location.origin
            ).href,
            // A restore into the tail starts loading at its landing.
            position: tailLanding(pendingLoad.position) ?? pendingLoad.position,
            manageSubtitles: !informationRef.current?.subtitleTracks.length,
            getQualityPreference: () => 'auto',
            onQualityChoices: (_qualities, currentQuality) => {
              if (active() && attachment === attachmentRevision)
                setSettings((current) => ({
                  ...current,
                  currentQuality
                }))
            },
            onSubtitleChoices: (subtitles) => {
              if (active() && attachment === attachmentRevision && !informationRef.current?.subtitleTracks.length)
                setSettings((current) => ({ ...current, subtitles }))
            },
            onPresentationControls: (controls) => {
              if (active() && attachment === attachmentRevision) {
                attachmentControls = controls
                if (informationRef.current?.subtitleTracks.length) controls.releaseSubtitles?.()
              }
            },
            getSubtitlePreference: () => informationRef.current?.subtitleTracks.length ? undefined : subtitlePreference,
            onSubtitlePreferenceChange: (preference) => {
              if (
                active() &&
                !informationRef.current?.subtitleTracks.length &&
                !terminal &&
                attachment === attachmentRevision &&
                snapshot?.jobId === data.jobId &&
                snapshot.sessionId === data.sessionId
              ) {
                subtitlePreference = preference
                setSettings((current) => ({ ...current, subtitle: preference }))
              }
            },
            onReady: () => {
              if (active() && !terminal && attachment === attachmentRevision) {
                attachmentReady = true
                subtitleOffset.refresh()
                subtitleRenderer.setClock(mediaStart, subtitleTimingOffset)
                const track = informationRef.current?.subtitleTracks.find((item) => item.key === subtitlePreference)
                if (!subtitleRenderer.isChoosing()) subtitleRenderer.select(videoId, track ?? null, informationRef.current?.subtitleFonts, informationRef.current?.subtitleTracks, subtitleRendererSupported, abort.signal, subtitleSourceRevision).catch((error: unknown) => {
                  if (error instanceof DOMException && error.name === 'AbortError') return
                  if (active()) setError(String(error))
                })
                applyPlayback()
                settleWaiting()
              }
            },
            onError: (failure) => {
              if (attachment === attachmentRevision) failAttachment(failure)
            }
          })
          // Attachment readiness applies playback intent; metadata restoration
          // retains the committed cursor until the actual timeline is seekable.
        } else if (previous?.revision !== data.revision || settledStatus) {
          applyPlayback()
        }
        if (
          (sourceSeekPosition !== null || restoringSeek) &&
          !seekChain &&
          !pendingLoad &&
          identity === loadedIdentity
        ) {
          attachmentRestored = false
          pendingLoad = {
            identity,
            position: Math.max(0, data.position - mediaStart)
          }
          restorePendingLoad()
        }
      } catch (error) {
        if (superseded()) return
        if (recoveryFenced.current && error instanceof DOMException && error.name === 'AbortError') return
        // A start or a restart that names a quality the video no longer offers plays in Auto
        // instead of ending playback. On Auto the refusal ends it as before.
        if (
          qualityPreference !== 'auto' &&
          (qualityRefused || (starting && isRequestedQualityUnavailable(error))) &&
          active()
        ) {
          qualityPreference = 'auto'
          acceptedQuality = 'auto'
          requestedPresentation = { ...requestedPresentation, quality: 'auto' }
          delivery = null
          setSettings((current) => ({ ...current, quality: 'auto', pendingQuality: null }))
          setError(qualityUnavailableMessage())
          await refresh(true, presentation, requestSignal)
          return
        }
        const refusal =
          error instanceof MediaCompatibilityError
            ? error
            : transcodeSessionLimitError(error) ?? partyNoStreamError(error)
        if (refusal && active()) {
          terminalError = refusal
          setError(refusal.message)
        }
        const status = isAxiosError(error) ? error.response?.status : undefined
        if (status === 410 && snapshot?.sessionId) {
          endSessions(
            (error as { response?: { data?: { reason?: unknown } } }).response
              ?.data?.reason
          )
          return
        }
        const transient =
          isAxiosError(error) &&
          !isCancel(error) &&
          (error.response === undefined ||
            (status !== undefined && status >= 500 && status <= 599))
        // Once signing accepted ownership, transport failures preserve its
        // preparation and cursor. A delayed media failure can still belong to
        // this outage after polling resumes; the next attachment consumes it.
        if (!initial && snapshot && transient) {
          observedDeliveryInterruption = true
          return
        }
        // The start's retries ran out: the server could not get the video started.
        if (starting && isTransientPlaybackStartFailure(error) && active()) {
          terminalError = new Error(playbackStartUnavailableMessage())
          setError(terminalError.message)
        }
        fail()
      } finally {
        pendingRefreshes--
      }
    }

    // The server no longer holds any of the signed sessions. Sessions that expired are replaced by
    // new ones at the same cursor, unless the ended ones were themselves an unproven replacement;
    // a failed or cancelled encode is not started again.
    const endSessions = (reason: unknown) => {
      const message =
        reason === 'failed'
          ? 'The video could not be converted for playback.'
          : reason === 'cancelled'
            ? 'Playback of this video was cancelled.'
            : reason !== 'expired' || restartUnproven
              ? 'Playback could not continue on a new session.'
              : null
      if (message !== null) {
        terminalError = new Error(message)
        setError(message)
        fail()
        return
      }
      const position = cursor()
      // A paused player continues paused. Its element must not start on the new session's
      // running status before the pause has reached it, so it waits for a new request to play.
      const paused = desiredStatus() === 'paused'
      if (paused) playbackStarted = false
      restartUnproven = true
      restart = { position, paused }
      controlError = null
      statusReconciliation = null
      cancelSeekReconciliation()
      canonicalSeekRecovery = null
      seekChain = null
      rebaseWaitOnReplacement()
      recoveryPosition = null
      localStatus = null
      localStatusOwner = null
      deferredStatusRevision = null
      completion = null
      progressPosition = null
      sourceSeekPosition = null
      setPendingSeekPosition(position)
      releaseAttachment()
      loadedIdentity = null
      loadedSet = null
      attachedCapability = null
      observedDeliveryInterruption = false
      snapshot = null
      // The negotiated delivery names the ended jobs; a new one is negotiated with the new start.
      delivery = null
      appliedRequest = requestRevision + 1
      changeState('preparing')
      refresh(true).catch(() => fail())
    }

    const readSeekState = (
      chain: PlaybackSeekChain,
      mode: SeekReconciliation['mode']
    ) => {
      let pending!: SeekReconciliation
      const state = new Promise<PlaybackSnapshot | null>((resolve) => {
        pending = {
          chain,
          mode,
          minimumReadRequest: requestRevision + 1,
          intentRevision: seekIntentRevision,
          resolve
        }
        seekReconciliation = pending
      })
      appliedRequest = Math.max(appliedRequest, pending.minimumReadRequest)
      refresh().catch(() => fail())
      return { pending, state }
    }

    const acceptSeekGeneration = (generation: number | null) => {
      if (generation !== null)
        updateWaiting((current) => acceptWaitGeneration(current, heldWait, generation))
    }

    const control = (
      action: 'seek' | 'pause' | 'resume' | 'progress',
      globalPosition = sourceSeekPosition ??
        recoveryPosition ??
        playbackPosition(),
      seekTarget?: PlaybackSeekTarget
    ) => {
      const current = snapshot
      const sessionId = current?.sessionId
      if (!sessionId || !current || !active() || terminal) return
      if (
        action === 'progress' &&
        (completed() ||
          recoveryPosition !== null ||
          sourceSeekPosition !== null ||
          pendingControls > 0 ||
          pendingLoad ||
          !current.ready ||
          current.status !== 'running' ||
          video.paused ||
          video.seeking ||
          Math.abs(globalPosition - (progressPosition ?? current.position)) < 1)
      )
        return
      const position = globalPosition
      const statusRevision =
        action === 'pause' || action === 'resume' ? ++localStatusRevision : null
      if (statusRevision !== null) {
        statusReconciliation = null
        localStatus = action === 'pause' ? 'paused' : 'running'
        localStatusOwner = { sessionId, jobId: current.jobId }
        if (seekChain) seekChain.pendingTarget = null
      }
      pendingControls++
      controls = controls
        .then(async () => {
          if (!active() || terminal) return
          const owned = () =>
            active() &&
            !terminal &&
            snapshot?.sessionId === sessionId &&
            snapshot.jobId === current.jobId &&
            (snapshot.status === 'running' || snapshot.status === 'paused')
          if ((statusRevision !== null || seekTarget) && !owned()) return
          if (
            action === 'progress' &&
            (completed() ||
              recoveryPosition !== null ||
              sourceSeekPosition !== null ||
              snapshot?.sessionId !== sessionId ||
              snapshot.generation !== current.generation ||
              snapshot.revision !== current.revision ||
              snapshot.status !== 'running' ||
              video.paused ||
              video.seeking)
          )
            return
          const chain = seekTarget?.chain
          if (seekTarget && chain) {
            if (!seekTarget.first && seekChain !== chain) return
            if (seekChain === chain) chain.started = true
            if (chain.pendingTarget === seekTarget) chain.pendingTarget = null
          }
          let seekHandled = false
          let uncertainSeek = false
          try {
            if (chain?.generation === null) {
              if (!snapshot || !owned()) {
                seekHandled = true
                return
              }
              chain.generation = snapshot.generation
            }
            const payload = {
              position: seekTarget?.position ?? position,
              action,
              ...(action === 'progress'
                ? { generation: current.generation, revision: current.revision }
                : {}),
              ...(chain
                ? {
                    generation: chain.generation,
                    requestId: crypto.randomUUID()
                  }
                : {})
            }
            if (chain)
              performance.mark('baander:seek-send', {
                detail: {
                  position: payload.position,
                  generation: payload.generation,
                  targetPosition: seekTarget?.position ?? null,
                  remaining: chain.remaining
                }
              })
            const send = () =>
              AXIOS_INSTANCE.post<PostTranscodeSessionPosition200>(
                apiPath`/api/transcode/sessions/${sessionId}/position`,
                payload,
                { signal: abort.signal, timeout: 5000 }
              )
            let response
            try {
              response = await send()
            } catch (error) {
              if (!chain || !isTransientControlFailure(error)) throw error
              uncertainSeek = true
              if (!owned()) {
                seekHandled = true
                return
              }
              try {
                response = await send()
              } catch (retryError) {
                if (!isTransientControlFailure(retryError)) throw retryError
                seekHandled = true
                if (!owned()) return
                if (seekChain === chain) seekChain = null
                chain.pendingTarget = null
                const waiting = readSeekState(chain, 'fallback')
                const canonical = await waiting.state
                if (!canonical || !owned()) return
                if (waiting.pending.intentRevision === seekIntentRevision) {
                  acceptSeekGeneration(canonical.generation)
                  canonicalSeekRecovery = seekIntentRevision
                  restoredPosition = null
                  appliedRequest = requestRevision + 1
                  await refresh()
                }
                return
              }
            }
            if (chain && !owned()) {
              seekHandled = true
              return
            }
            const { data } = response
            // The endpoint also answers 200 for a session that has ended. Only a seek the session
            // accepted into a generation shows that it is held, so a later expiry is a new one.
            if (
              snapshot?.sessionId === sessionId &&
              data.data?.acceptedGeneration !== undefined
            )
              restartUnproven = false
            if (
              chain &&
              uncertainSeek &&
              data.data?.acceptedGeneration === undefined &&
              seekChain === chain
            ) {
              const waiting = readSeekState(chain, 'rebase')
              const canonical = await waiting.state
              if (!canonical || !owned() || seekChain !== chain) {
                seekHandled = true
                return
              }
              chain.generation = canonical.generation
            } else if (chain && seekChain === chain) {
              if (data.data?.acceptedGeneration === undefined) seekChain = null
              else chain.generation = data.data.acceptedGeneration
            }
          } catch (error) {
            if (chain && !owned()) {
              seekHandled = true
              return
            }
            if (chain && seekChain === chain) seekChain = null
            throw error
          } finally {
            if (chain) {
              chain.remaining--
              if (
                !seekHandled &&
                (seekChain !== chain || chain.remaining === 0)
              ) {
                // Only a read started after acceptance may replace this attachment.
                if (uncertainSeek) {
                  canonicalSeekRecovery = seekIntentRevision
                  restoredPosition = null
                }
                if (seekChain === chain || seekChain === null)
                  acceptSeekGeneration(chain.generation)
                appliedRequest = requestRevision + 1
                await refresh()
              }
            }
          }
          if (
            action === 'progress' &&
            snapshot?.generation === current.generation
          )
            progressPosition = position
          if (!chain) await refresh()
        })
        .catch(async (error) => {
          // A control that fails after its session was replaced says nothing about the new one.
          if (snapshot?.sessionId !== sessionId) return
          controlError = error
          if (
            (action === 'progress' || statusRevision !== null) &&
            isTransientControlFailure(error)
          ) {
            if (statusRevision === null) return
            if (
              !active() ||
              terminal ||
              snapshot?.sessionId !== sessionId ||
              snapshot.jobId !== current.jobId ||
              statusRevision !== localStatusRevision
            )
              return
            statusReconciliation = {
              sessionId,
              jobId: current.jobId,
              statusRevision,
              minimumReadRequest: requestRevision + 1
            }
            await refresh()
            return
          }
          // A failed control belongs to the session that submitted it.
          if (
            snapshot?.sessionId === sessionId &&
            snapshot.jobId === current.jobId
          )
            fail(false)
        })
        .finally(() => {
          pendingControls--
          if (
            statusRevision !== null &&
            statusRevision === localStatusRevision &&
            statusReconciliation?.statusRevision !== statusRevision
          ) {
            if (seekChain?.started) deferredStatusRevision = statusRevision
            else {
              localStatus = null
              applyPlayback()
            }
          }
        })
    }

    // A new attachment cannot seek straight into the tail of a session's presentation, its end
    // included. hls.js ends its media source only after it has seen a fragment playing, which
    // takes an element that has settled on decoded media; and until the media source has ended,
    // the last frames of the stream do not decode, so a seek into them stays pending for good.
    // Such a restore therefore first lands where the tail starts, stays there long enough for
    // hls.js to notice, and then goes to its target.
    const tailLanding = (nativeTarget: number): number | null => {
      const nativeEnd = sourceDuration - mediaStart
      if (
        !snapshot?.sessionId ||
        sourceDuration <= 0 ||
        nativeEnd - nativeTarget >= SOURCE_END_APPROACH
      )
        return null
      return Math.max(0, nativeEnd - SOURCE_END_APPROACH)
    }
    // Answers whether the target in the tail may be sought now.
    const approachTail = (landing: number): boolean => {
      if (sourceEndSeek?.attachment !== attachmentRevision)
        sourceEndSeek = {
          attachment: attachmentRevision,
          since: Date.now(),
          landedAt: null,
          endSoughtAt: null
        }
      const approach = sourceEndSeek
      if (approach.landedAt !== null)
        return Date.now() - approach.landedAt >= SOURCE_END_DWELL_MS
      // A landing that never decodes gives way to the seek to the target and its own grace.
      if (
        landing === 0 ||
        Date.now() - approach.since >= SOURCE_END_SEEK_GRACE_MS
      ) {
        approach.landedAt = 0
        return true
      }
      const landed = Math.abs(video.currentTime - landing) <= 0.05
      if (
        landed &&
        !video.seeking &&
        video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA
      ) {
        approach.landedAt = Date.now()
        window.setTimeout(restorePendingLoad, SOURCE_END_DWELL_MS)
      } else if (!landed && !video.seeking) {
        restoredPosition = landing
        video.currentTime = landing
      }
      return false
    }
    const restorePendingLoad = () => {
      if (!active() || terminal || !attachmentReady) return
      if (sourceSeekPosition !== null && seekChain) return
      const load = pendingLoad
      if (!load && waitingForRecoveryBuffer) applyPlayback()
      if (
        load &&
        snapshot?.ready &&
        `${snapshot.jobId}:${snapshot.generation}:${snapshot.renditionSet}` ===
          load.identity
      ) {
        if (video.readyState < HTMLMediaElement.HAVE_METADATA) return
        // Seeking an already starting native HLS stream can flush its initial
        // buffer before the next fragment is available. Allow small native preroll.
        let nativeTarget = load.position
        const sourceEnd =
          sourceDuration > 0 &&
          Math.abs(mediaStart + load.position - sourceDuration) < 0.000001
        const lastEnd =
          video.seekable.length > 0
            ? video.seekable.end(video.seekable.length - 1)
            : null
        // Only the known source EOF may round back to a published native end.
        // Ordinary seeks must wait for their actual target to become seekable.
        if (
          sourceEnd &&
          Number.isFinite(video.duration) &&
          video.duration > 0 &&
          lastEnd !== null &&
          nativeTarget > lastEnd &&
          nativeTarget - lastEnd <= 0.1
        )
          nativeTarget = lastEnd
        const landing = tailLanding(nativeTarget)
        if (landing !== null && !approachTail(landing)) {
          applyPlayback()
          return
        }
        // Should the seek into the tail stay pending all the same, the element stands at its
        // target without reporting the seek done, and the restore settles without it.
        const pendingAtSourceEnd =
          landing !== null &&
          video.seeking &&
          sourceEndSeek?.attachment === attachmentRevision &&
          sourceEndSeek.endSoughtAt !== null &&
          Math.abs(video.currentTime - nativeTarget) <= 0.05 &&
          Date.now() - sourceEndSeek.endSoughtAt >= SOURCE_END_SEEK_GRACE_MS
        // A landing that was given up may still be seeking; the seek to the target replaces it.
        const landingGivenUp =
          landing !== null &&
          sourceEndSeek?.attachment === attachmentRevision &&
          sourceEndSeek.landedAt === 0 &&
          sourceEndSeek.endSoughtAt === null
        if (
          video.seeking &&
          canonicalSeekRecovery !== seekIntentRevision &&
          !pendingAtSourceEnd &&
          !landingGivenUp
        ) {
          applyPlayback()
          return
        }
        const alreadyAtStart = nativeTarget === 0 && video.currentTime <= 0.05
        const atTarget =
          alreadyAtStart || Math.abs(video.currentTime - nativeTarget) <= 0.05
        const seekable = Array.from(
          { length: video.seekable.length },
          (_, index) =>
            nativeTarget >= video.seekable.start(index) &&
            nativeTarget <= video.seekable.end(index)
        ).some(Boolean)
        // Metadata can precede a usable native timeline. Keep the committed
        // cursor until the target is available rather than seeking into a clamp.
        if (!atTarget && !seekable) {
          applyPlayback()
          return
        }
        if (
          video.seeking &&
          canonicalSeekRecovery === seekIntentRevision &&
          restoredPosition !== null &&
          Math.abs(restoredPosition - nativeTarget) <= 0.05
        ) {
          applyPlayback()
          return
        }
        restoredPosition = null
        restoredSourceEnd = sourceEnd ? nativeTarget : null
        if (
          !atTarget ||
          (video.seeking && canonicalSeekRecovery === seekIntentRevision)
        ) {
          restoredPosition = nativeTarget
          video.currentTime = nativeTarget
          if (
            landing !== null &&
            sourceEndSeek?.attachment === attachmentRevision
          )
            sourceEndSeek.endSoughtAt ??= Date.now()
        }
        applyPlayback()
        if (
          (video.seeking && !pendingAtSourceEnd) ||
          Math.abs(video.currentTime - nativeTarget) > 0.05
        )
          return
        settledWhileSeeking = video.seeking
        if (retiringPlayback?.attachment === attachmentRevision) {
          retiringPlayback = null
          applyPlayback()
        }
        pendingLoad = null
        canonicalSeekRecovery = null
        attachmentRestored = true
        if (recoveringPresentation) {
          presentationRestore = null
          recoveringPresentation = false
        }
        if (
          sourceEnd &&
          snapshot.status === 'paused' &&
          desiredStatus() !== 'running' &&
          snapshot.sessionId
        ) {
          completion = {
            sessionId: snapshot.sessionId,
            jobId: snapshot.jobId,
            generation: snapshot.generation
          }
          changeState('ended')
        }
        reloadCursor = null
        clearSourceSeek()
        setCurrentTime(playbackPosition())
        applyPlayback()
        settleWaiting()
      }
    }
    const enqueueSeek = (position: number) => {
      if (!snapshot?.sessionId) return
      performance.mark('baander:seek-intent', {
        detail: {
          position,
          chain: seekChain === null ? 'new' : 'existing',
          started: seekChain?.started ?? null,
          remaining: seekChain?.remaining ?? null,
          pendingTarget: seekChain?.pendingTarget?.position ?? null
        }
      })
      completion = null
      seekIntentRevision++
      updateWaiting((current) => awaitSeekAcceptance(current, heldWait))
      if (canonicalSeekRecovery !== null) {
        canonicalSeekRecovery = null
        pendingLoad = null
        restoredPosition = null
      }
      restoredSourceEnd = null
      if (seekChain?.pendingTarget) seekChain.pendingTarget.position = position
      else {
        const first = seekChain === null
        if (!seekChain) {
          seekChain = {
            sessionId: snapshot.sessionId,
            jobId: snapshot.jobId,
            attachment: loadedIdentity ?? '',
            started: false,
            generation:
              seekReconciliation?.mode === 'fallback'
                ? null
                : snapshot.generation,
            remaining: 0,
            pendingTarget: null
          }
        }
        const target: PlaybackSeekTarget = { chain: seekChain, position, first }
        if (!first || seekChain.generation === null)
          seekChain.pendingTarget = target
        seekChain.remaining++
        control('seek', position, target)
      }
    }
    const finish = () => {
      if (completed()) return true
      if (
        !active() ||
        terminal ||
        !snapshot?.sessionId ||
        video.error ||
        !video.ended ||
        video.seeking ||
        !attachmentReady ||
        !attachmentRestored ||
        pendingLoad ||
        seekChain ||
        sourceSeekPosition !== null ||
        loadedIdentity !==
          `${snapshot.jobId}:${snapshot.generation}:${snapshot.renditionSet}` ||
        sourceDuration <= 0 ||
        Math.abs(mediaStart + video.currentTime - sourceDuration) > 0.1
      )
        return false
      completion = {
        sessionId: snapshot.sessionId,
        jobId: snapshot.jobId,
        generation: snapshot.generation
      }
      restoredSourceEnd = video.currentTime
      setCurrentTime(sourceDuration)
      callbacks.current.onTimeUpdate?.(sourceDuration, sourceDuration)
      changeState('ended')
      if (canControlStatus() && desiredStatus() === 'running')
        control('pause', sourceDuration)
      viewingAction('end', sourceDuration)
      callbacks.current.onCompleted?.()
      return true
    }
    // Play on a movie that stands at its source end starts it again from zero. A player that
    // reached the end itself remembers its completion; any other one, such as a fresh player
    // prepared at the end, is told so by the caller.
    const replay = (standsAtSourceEnd = false) => {
      if ((!completed() && !standsAtSourceEnd) || !active() || terminal)
        return false
      completion = null
      playbackStarted = true
      retiringPlayback = {
        attachment: attachmentRevision,
        suppressPause: !video.paused
      }
      pauseVideo()
      seek(0)
      if (canControlStatus() && desiredStatus() === 'paused')
        control('resume', 0)
      return true
    }
    const updateDuration = () => {
      if (!active()) return
      if (
        snapshot?.sessionId === null &&
        Number.isFinite(video.duration) &&
        video.duration > 0
      ) {
        sourceDuration = video.duration
        snapshot.duration = video.duration
      }
      if (snapshot?.duration !== null && snapshot?.duration !== undefined)
        setDuration(snapshot.duration)
    }
    video.addEventListener('durationchange', updateDuration)
    video.addEventListener('loadedmetadata', () => {
      if (!active()) return
      updateDuration()
      restorePendingLoad()
      // An attachment that is ready plays before its metadata arrives.
      if (!completed()) changeState(video.paused ? 'loaded' : 'playing')
    })
    for (const event of [
      'durationchange',
      'loadeddata',
      'canplay',
      'progress'
    ]) {
      video.addEventListener(event, restorePendingLoad)
    }
    video.addEventListener('timeupdate', () => {
      if (
        terminal ||
        recoveryPosition !== null ||
        sourceSeekPosition !== null ||
        pendingLoad
      )
        return
      const position = completed() ? sourceDuration : playbackPosition()
      setCurrentTime(position)
      callbacks.current.onTimeUpdate?.(
        position,
        snapshot?.duration ?? mediaStart + video.duration
      )
    })
    for (const event of ['play', 'pause', 'emptied']) {
      video.addEventListener(event, () => {
        settledPaused = video.paused
      })
    }
    video.addEventListener('play', () => {
      if (video.paused) return
      endReported = false
      if (recoveryFenced.current || (coordinated && !executionPermitted)) {
        pauseVideo()
        return
      }
      if (replay()) return
      if (retiringPlayback?.attachment === attachmentRevision) {
        retiringPlayback.suppressPause = true
        pauseVideo()
      }
      playbackStarted = true
      changeState('playing')
      viewingTick()
      if (attachmentReady && canControlStatus() && desiredStatus() === 'paused')
        control('resume')
    })
    video.addEventListener('pause', () => {
      if (!video.paused) return
      if (video.error) {
        failAttachment(nativeFailure())
        return
      }
      if (
        retiringPlayback?.attachment === attachmentRevision &&
        retiringPlayback.suppressPause
      ) {
        retiringPlayback.suppressPause = false
        return
      }
      if (finish()) return
      if (snapshot?.sessionId === null) playbackStarted = false
      changeState('paused')
      viewingTick()
      viewingAction('pause')
      if (
        attachmentReady &&
        canControlStatus() &&
        desiredStatus() === 'running'
      )
        control('pause')
    })
    video.addEventListener('seeked', () => {
      if (
        !snapshot?.ready ||
        loadedIdentity !==
          `${snapshot.jobId}:${snapshot.generation}:${snapshot.renditionSet}`
      )
        return
      if (pendingLoad) {
        if (
          Math.abs(video.currentTime - pendingLoad.position) <= 0.05 ||
          (restoredSourceEnd !== null &&
            Math.abs(video.currentTime - restoredSourceEnd) <= 0.05) ||
          (restoredPosition !== null &&
            Math.abs(video.currentTime - restoredPosition) <= 0.05)
        )
          restorePendingLoad()
        return
      }
      restoredPosition = null
      settledWhileSeeking = false
    })
    video.addEventListener('seeking', () => {
      if (completed() && !video.paused && video.currentTime <= 0.05 && replay())
        return
      if (
        !active() ||
        sourceSeekPosition !== null ||
        !snapshot?.ready ||
        !snapshot.sessionId ||
        pendingLoad ||
        loadedIdentity !==
          `${snapshot.jobId}:${snapshot.generation}:${snapshot.renditionSet}`
      )
        return
      if (
        restoredPosition !== null &&
        Math.abs(video.currentTime - restoredPosition) <= 0.05
      )
        return
      if (
        restoredSourceEnd !== null &&
        Math.abs(video.currentTime - restoredSourceEnd) <= 0.05
      )
        return
      // Player-internal seeks (buffer-gap corrections, attachment restores) must not
      // become server seeks: a server seek restarts the encoders into a new generation
      // and replaces the attachment, which flushes the buffer and invites the next
      // correction. The moved cursor reaches the server through progress reports.
      performance.mark('baander:native-seek', {
        detail: {
          currentTime: video.currentTime,
          snapshotPosition: snapshot.position
        }
      })
    })
    const seek = (time: number) => {
      performance.mark('baander:seek-entry', {
        detail: {
          time,
          active: active(),
          terminal,
          snapshot: Boolean(snapshot),
          session: snapshot?.sessionId ?? null,
          sourceDuration
        }
      })
      if (
        !active() ||
        terminal ||
        (!snapshot && !presentationRestore) ||
        !Number.isFinite(time) ||
        sourceDuration <= 0
      )
        return
      const position = Math.max(0, Math.min(sourceDuration, time))
      joinWaiting('skip', position)
      if (!snapshot && presentationRestore) {
        presentationRestore.position = position
        if (restart) restart.position = position
        sourceSeekPosition = position
        setPendingSeekPosition(position)
        return
      }
      if (!snapshot) return
      if (!snapshot.sessionId) {
        video.currentTime = position
        setCurrentTime(position)
        return
      }
      sourceSeekPosition = position
      setPendingSeekPosition(position)
      enqueueSeek(position)
    }
    // A session that accepted a skip takes a pause or a play while the media at its target is produced.
    const skipping = () => Boolean(snapshot?.sessionId) && sourceSeekPosition !== null
    const requestPlay = () => {
      if (!active() || terminal || recoveryFenced.current) return
      executionPermitted = true
      // Without a transcode session the element restarts an ended source by itself.
      if (
        replay(
          Boolean(snapshot?.sessionId) && !seekChain && atSourceEnd(cursor())
        )
      )
        return
      playbackStarted = true
      if (presentationRestore) presentationRestore.paused = false
      if (restart) restart.paused = false
      if ((canControlStatus() || skipping()) && desiredStatus() === 'paused')
        control('resume')
      if (attachmentReady) playVideo()
    }
    const requestPause = () => {
      if (!active() || terminal) return
      executionPermitted = false
      playbackStarted = false
      if (presentationRestore) presentationRestore.paused = true
      if (restart) restart.paused = true
      if ((canControlStatus() || skipping()) && desiredStatus() === 'running')
        control('pause')
      pauseVideo()
    }
    seekRef.current = seek
    playRef.current = requestPlay
    pauseRef.current = requestPause
    for (const event of ['loadeddata', 'canplay', 'seeked', 'pause', 'playing']) {
      video.addEventListener(event, settleWaiting)
    }
    // A stall is the element running dry outside any other wait, for longer than a blink, with
    // less media ahead of the playhead than a recovery needs.
    video.addEventListener('waiting', () => {
      if (!callbacks.current.waiting) return
      if (stallTimer !== null) window.clearTimeout(stallTimer)
      const at = performance.now()
      stalledAt = video.currentTime
      stallTimer = window.setTimeout(() => {
        stallTimer = null
        if (
          !active() ||
          terminal ||
          stalledAt === null ||
          video.paused ||
          callbacks.current.waiting?.read() ||
          hasRecoveryRunway()
        )
          return
        holdWait(updateWaiting((current) => beginStallWait(current, at)))
      }, WAITING_SPINNER_DELAY_MS)
    })
    video.addEventListener('playing', endStall)
    video.addEventListener('pause', endStall)
    video.addEventListener('timeupdate', () => {
      if (stalledAt !== null && video.currentTime > stalledAt + 0.05) endStall()
    })
    video.addEventListener('ended', () => {
      if (finish()) return
      if (
        active() &&
        !terminal &&
        attachmentReady &&
        video.ended &&
        !seekChain &&
        sourceSeekPosition === null &&
        !pendingLoad &&
        (snapshot?.status === 'running' || snapshot?.status === 'paused')
      ) {
        changeState('ended')
        // Without a transcode session the element's own end is the completion, reported once
        // until the element plays again.
        if (snapshot.sessionId === null && !endReported) {
          endReported = true
          viewingAction('end', sourceDuration)
          callbacks.current.onCompleted?.()
        }
      }
    })
    video.addEventListener('error', () => {
      if (attachmentReady) failAttachment(nativeFailure())
    })
    const observe = (): PlaybackObservation => ({
      observedState: terminal ? 'unknown' : video.paused ? 'paused' : 'playing',
      position: cursor(),
      volume: video.volume
    })
    const waitFor = async (
      condition: () => boolean,
      signal: AbortSignal,
      epoch = executionEpoch
    ) => {
      while (true) {
        signal.throwIfAborted()
        if (!active() || recoveryFenced.current || epoch !== executionEpoch)
          throw new DOMException('Video execution was replaced.', 'AbortError')
        if (nativePlayError) throw nativePlayError
        if (controlError) throw controlError
        if (terminal)
          throw (
            terminalError ?? new Error('Video source could not be prepared.')
          )
        if (condition()) return
        await new Promise<void>((resolve) => window.setTimeout(resolve, 20))
      }
    }
    const settled = () =>
      attachmentReady &&
      attachmentRestored &&
      !pendingLoad &&
      !seekChain &&
      sourceSeekPosition === null &&
      (!video.seeking || settledWhileSeeking)
    const standsAt = (position: number) =>
      settled() &&
      video.readyState >= HTMLMediaElement.HAVE_CURRENT_DATA &&
      Math.abs(cursor() - position) <= 0.05
    const ready = async (signal: AbortSignal) => {
      await waitFor(() => {
        restorePendingLoad()
        return (
          settled() &&
          (!waitingForRecoveryBuffer || !playbackStarted || desiredStatus() !== 'running')
        )
      }, signal)
    }
    // A cursor named before the session knows its duration goes to the session at once: the start
    // that has not answered yet carries it as the cursor to continue from, and a session that has
    // answered without media seeks there now. The encode then begins at the cursor instead of
    // publishing from zero, and the player attaches once. Without a duration the cursor is not
    // clamped; the worker holds a cursor past the end at its last segment.
    const startAt = (position: number, paused = false) => {
      if (
        terminal ||
        presentationRestore ||
        sourceDuration > 0 ||
        !Number.isFinite(position) ||
        position <= 0
      )
        return
      if (!snapshot) {
        if (startingRefreshes === 0) return
        restart = { position, paused: paused || (restart?.paused ?? false) }
      } else if (
        !snapshot.sessionId ||
        snapshot.ready ||
        seekChain ||
        sourceSeekPosition !== null
      )
        return
      sourceSeekPosition = position
      setPendingSeekPosition(position)
      if (snapshot) enqueueSeek(position)
    }
    // A replacement retains the source cursor while its new session is being admitted.
    const readyToSeek = async (signal: AbortSignal) => {
      await waitFor(() => snapshot !== null || presentationRestore !== null, signal)
      // Without a transcode session the element is its own clock and has to be loaded first.
      if (snapshot?.sessionId === null) await ready(signal)
      else await waitFor(() => sourceDuration > 0, signal)
    }
    const ownsPresentation = () =>
      active() &&
      !recoveryFenced.current &&
      callbacks.current.canControlPresentation?.() !== false
    const locallyControlled = () =>
      recoverySupported &&
      coordinated &&
      video.disableRemotePlayback &&
      video.disablePictureInPicture &&
      !video.controls &&
      video.getAttribute('x-webkit-airplay') === 'deny' &&
      video.remote?.state === 'disconnected'
    const fence = (): PlaybackObservation | null => {
      recoveryFenced.current = true
      executionEpoch++
      executionPermitted = false
      playbackStarted = false
      const position = playbackPosition()
      pauseVideo()
      return video.paused && locallyControlled()
        ? { observedState: 'stopped', position, volume: video.volume }
        : null
    }
    const waitForPendingWork = async (
      pending: () => boolean,
      signal: AbortSignal
    ) => {
      while (pending()) {
        signal.throwIfAborted()
        if (!active()) {
          throw new DOMException('Video execution was replaced.', 'AbortError')
        }
        await new Promise<void>((resolve) => window.setTimeout(resolve, 20))
      }
      signal.throwIfAborted()
    }
    // A stop retires the presentation only while the playback session names this tab. Releasing a
    // preparation, which the session never handed to this tab, retires it either way.
    const quiesce = async (
      signal: AbortSignal,
      retirePresentation: 'never' | 'owned' | 'prepared' = 'never'
    ) => {
      const retiring = () =>
        retirePresentation === 'prepared'
          ? active() && !recoveryFenced.current
          : retirePresentation === 'owned' && ownsPresentation()
      signal.throwIfAborted()
      const position = cursor()
      presentationRevision++
      retryPresentationRecovery = null
      presentationQuiescing = true
      requestedPresentation = { ...acceptedAudio, quality: acceptedQuality }
      setSettings((current) => ({
        ...current,
        pendingAudio: null,
        pendingQuality: null
      }))
      executionEpoch++
      executionPermitted = false
      playbackStarted = false
      if (presentationRestore) presentationRestore.paused = true
      pauseVideo()
      try {
        await waitForPendingWork(
          () => pendingControls > 0 || pendingPresentationMutations > 0,
          signal
        )
        if (retiring()) {
          stopping = true
          // A delivery or signing request already in flight can still allocate the session.
          await waitForPendingWork(() => pendingRefreshes > 0, signal)
          const sessionId = presentationSessionId ?? snapshot?.sessionId
          if (sessionId && retiring()) {
            await retirePresentationSession(sessionId)
          }
          signal.throwIfAborted()
        } else if (presentationCancellationError) {
          throw presentationCancellationError
        }
        pauseVideo()
        return { ...observe(), position }
      } finally {
        if (retirePresentation !== 'never') stopping = false
        presentationQuiescing = false
      }
    }
    const execution: VideoExecution = {
      localRecovery: {
        get eligible() {
          return locallyControlled()
        },
        fence,
        rearmAfterRegistration: () => {
          recoveryFenced.current = false
          if (!snapshot && startingRefreshes === 0) refresh(true).catch(() => fail())
        }
      },
      ready,
      observe,
      prepare: async (position, playing, signal) => {
        signal.throwIfAborted()
        // The start of a player prepared before finds its first frame on screen: nothing to wait for.
        if (callbacks.current.waiting?.read() || !standsAt(position))
          joinWaiting('start', position > 0 ? position : null)
        preparingPlayback++
        try {
          preparedStart = { position, paused: !playing }
          startAt(position, !playing)
          await readyToSeek(signal)
          const target =
            playing && atSourceEnd(position)
              ? 0
              : sourceDuration > 0
                ? Math.max(0, Math.min(sourceDuration, position))
                : position
          if (Math.abs(cursor() - target) > 0.05)
            await execution.execute('seek', target, signal)
          // A prepare answers once the target can play, so the source of a transfer keeps playing
          // until then; only a seek command answers at the session's acceptance.
          await ready(signal)
        } finally {
          preparingPlayback--
        }
      },
      execute: async (action, value, signal) => {
        signal.throwIfAborted()
        const epoch = executionEpoch
        controlError = null
        nativePlayError = null
        if (action === 'stop') {
          const observation = await quiesce(signal, 'owned')
          cleanup()
          return { ...observation, observedState: 'stopped' }
        }
        // A pause during a skip applies before the skip's target is attached, so the target
        // arrives paused instead of playing first.
        const pausesSkip = action === 'pause' && sourceSeekPosition !== null
        // A seek names a new target, so it does not wait for a restore of the old one to settle;
        // it needs the session's duration, which arrives with the first prepared snapshot.
        if (action === 'seek') await readyToSeek(signal)
        else if (
          (!presentationRestore && !waitingForRecoveryBuffer && !pausesSkip) ||
          (action !== 'play' && action !== 'pause')
        )
          await ready(signal)
        const cancel = () => {
          executionEpoch++
          executionPermitted = false
          playbackStarted = false
          pauseVideo()
        }
        signal.addEventListener('abort', cancel, { once: true })
        try {
          if (action === 'play') requestPlay()
          // A player that finished its video stands paused at the end and has paused its session
          // there. A pause asked of it has nothing left to do: it sends no second pause, and it
          // leaves the player free to be played again from the start.
          else if (action === 'pause') {
            if (!completed()) requestPause()
          } else if (action === 'seek') {
            if (value === undefined || !Number.isFinite(value))
              throw new Error('Video seek position is invalid.')
            seek(value)
          } else if (action === 'volume') {
            if (
              value === undefined ||
              !Number.isFinite(value) ||
              value < 0 ||
              value > 1
            )
              throw new Error('Video volume is invalid.')
            video.volume = value
          }
          await waitFor(
            () =>
              pendingControls === 0 &&
              statusReconciliation === null &&
              !seekReconciliation,
            signal,
            epoch
          )
          // A transcode session confirms a seek once it accepted it and the player read back the
          // generation it accepted; the media at the target may still be produced. Without a
          // session the element seeks the file itself, so the seek holds until it stands there.
          if (action === 'seek') {
            if (snapshot?.sessionId) await waitFor(() => !seekChain, signal, epoch)
            else await ready(signal)
          }
          await waitFor(() => !nativePlayPending, signal, epoch)
          await nativePlay
          await waitFor(
            () =>
              action === 'play'
                ? !video.paused
                : action === 'pause'
                  ? video.paused
                  : true,
            signal,
            epoch
          )
          const observed = observe()
          if (action === 'seek') viewingAction('seek', observed.position)
          return observed
        } finally {
          signal.removeEventListener('abort', cancel)
        }
      },
      quiesce,
      release: async (signal) => {
        signal.throwIfAborted()
        controlError = null
        nativePlayError = null
        const observation = await quiesce(signal, 'prepared')
        cleanup()
        return { ...observation, observedState: 'stopped' }
      }
    }
    const assertPresentationAvailable = () => {
      if (!ownsPresentation() || presentationQuiescing) {
        throw new Error('Video presentation is unavailable.')
      }
    }

    const preparePresentationReplacement = (
      position: number,
      paused: boolean
    ) => {
      retiringPlayback = {
        attachment: attachmentRevision,
        suppressPause: true
      }
      pauseVideo()
      playbackStarted = !paused
      restart = { position, paused }
      cancelSeekReconciliation()
      seekChain = null
      canonicalSeekRecovery = null
      clearSourceSeek()
      releaseAttachment()
      snapshot = null
      loadedIdentity = null
      loadedSet = null
      localStatusRevision++
      statusReconciliation = null
      localStatus = null
      localStatusOwner = null
      attachedCapability = null
      recoveryPosition = null
      delivery = null
      terminal = false
      terminalError = null
      controlError = null
      appliedRequest = requestRevision + 1
      changeState('preparing')
    }

    const retirePresentationSession = async (sessionId: string) => {
      try {
        await AXIOS_INSTANCE.delete(
          `/api/transcode/sessions/${encodeURIComponent(sessionId)}`,
          { signal: abort.signal, timeout: 5000 }
        )
        presentationSessionId = null
        presentationCancellationError = null
      } catch (error) {
        presentationCancellationError = error
        throw error
      }
    }

    const enqueuePresentationMutation = (mutate: () => Promise<void>) => {
      const previousMutation = presentationMutations
      pendingPresentationMutations++
      const mutation = previousMutation.then(mutate).finally(() => {
        pendingPresentationMutations--
      })
      presentationMutations = mutation.catch(() => {})
      return mutation
    }

    const changePresentation = async (
      patch: Partial<AudioPresentation & { quality: QualityPreference }>,
      requestSignal = abort.signal,
      subtitleIntentRevision?: number
    ) => {
      requestSignal.throwIfAborted()
      assertPresentationAvailable()
      const revision = ++presentationRevision
      retryPresentationRecovery = null
      const selection = { ...requestedPresentation, ...patch }
      requestedPresentation = selection
      const owned = () => ownsPresentation() && revision === presentationRevision
      const assertRecoveryOwned = () => {
        if (!owned()) {
          throw new DOMException(
            'Presentation selection was replaced.',
            'AbortError'
          )
        }
      }
      const assertOwned = () => {
        requestSignal.throwIfAborted()
        assertRecoveryOwned()
      }
      const audio = {
        audioStreamIndex: selection.audioStreamIndex,
        audioOffsetMs: selection.audioOffsetMs
      }
      // The change shows at the input; the queued mutation replaces the picture under it.
      const wait = beginChangeWaiting(
        subtitleIntentRevision !== undefined
          ? 'subtitles'
          : patch.quality !== undefined
            ? 'quality'
            : patch.audioStreamIndex !== undefined || patch.audioOffsetMs !== undefined
              ? 'audio'
              : undefined,
        cursor()
      )
      setError(null)
      setSettings((current) => ({
        ...current,
        pendingAudio:
          patch.audioStreamIndex !== undefined ||
          patch.audioOffsetMs !== undefined ||
          audio.audioStreamIndex !== acceptedAudio.audioStreamIndex ||
          audio.audioOffsetMs !== acceptedAudio.audioOffsetMs
            ? audio
            : null,
        pendingQuality:
          patch.quality !== undefined || selection.quality !== acceptedQuality
            ? selection.quality
            : null
      }))
      const mutate = async () => {
        assertOwned()
        try {
          const position = cursor()
          const paused = presentationRestore?.paused ?? (
            desiredStatus() !== 'running' || !playbackStarted
          )
          const restoring = { position, paused }
          presentationRestore = restoring
          recoveringPresentation = false
          const sessionId = presentationSessionId ?? snapshot?.sessionId
          // The replacement attaches new media at the cursor, so the wait accepts whichever
          // generation it reports.
          updateWaiting((current) => acceptWaitGeneration(current, wait, 0))
          preparePresentationReplacement(position, paused)
          if (sessionId) {
            await retirePresentationSession(sessionId)
            assertOwned()
          }
          const requestId = await (clientRequestId ??=
            getPlaybackClientRequestId(abort.signal))
          assertOwned()
          const capabilities = await detectDestinationCapabilities(video, 'video')
          assertOwned()
          const negotiate = (quality: QualityPreference) => negotiateMediaDelivery(
            {
              kind: 'video',
              id: videoId,
              capabilities: partyCapabilities(capabilities),
              requestId,
              ...audio,
              ...subtitleFields(),
              ...(quality === 'auto'
                ? {}
                : { qualityTier: quality })
            },
            requestSignal,
            () => owned() && !requestSignal.aborted
          )
          let quality = selection.quality
          let decision = await negotiate(quality)
          // A quality the video does not offer plays in Auto, as a refused start does.
          if (
            quality !== 'auto' &&
            decision.kind === 'incompatible' &&
            decision.reason === 'requested_quality_unavailable'
          ) {
            assertOwned()
            quality = 'auto'
            requestedPresentation = { ...requestedPresentation, quality }
            setError(qualityUnavailableMessage())
            decision = await negotiate(quality)
          }
          if (decision.kind === 'copy' && decision.sessionId) {
            presentationSessionId = decision.sessionId
          }
          assertOwned()
          rememberSourceQuality(decision)
          if (decision.kind === 'incompatible') {
            throw new MediaCompatibilityError(decision.reason)
          }
          audioSelection = audio
          qualityPreference = quality
          playbackStarted = !restoring.paused
          restart = { position: cursor(), paused: restoring.paused }
          delivery = decision
          await refresh(true, revision, requestSignal)
          await waitFor(() => {
            assertOwned()
            restorePendingLoad()
            return (
              attachmentReady &&
              attachmentRestored &&
              !pendingLoad &&
              !seekChain &&
              sourceSeekPosition === null
            )
          }, requestSignal)
          assertOwned()
          acceptedAudio = audio
          // The start falls back to Auto when the server no longer offers the chosen quality.
          acceptedQuality = qualityPreference
          rememberSubtitle()
          presentationRestore = null
          setSettings((current) => ({
            ...current,
            ...audio,
            quality: acceptedQuality,
            pendingAudio: null,
            pendingQuality: null
          }))
        } catch (error) {
          if (active() && revision === presentationRevision) {
            endWaiting()
            requestedPresentation = { ...acceptedAudio, quality: acceptedQuality }
            audioSelection = acceptedAudio
            qualityPreference = acceptedQuality
            if (subtitleIntentRevision === subtitleSelectionRevision) {
              subtitlePreference = acceptedSubtitle.preference
              subtitleRendererSupported = acceptedSubtitle.rendererSupported
              subtitleTimingOffset = acceptedSubtitle.offsetMs
              subtitleSourceRevision = acceptedSubtitle.revision
              subtitleRenderer.clear()
              subtitleOffset.setOffset(subtitleTimingOffset)
              subtitleRenderer.setClock(mediaStart, subtitleTimingOffset)
            }
            const restore = presentationRestore
            if (restore && owned()) {
              const position = cursor()
              preparePresentationReplacement(position, restore.paused)
              presentationRestore = { position, paused: restore.paused }
              recoveringPresentation = true
            }
            setSettings((current) => ({
              ...current,
              pendingAudio: null,
              pendingQuality: null,
              subtitle: subtitlePreference ?? 'off',
              subtitleOffsetMs: subtitleTimingOffset
            }))
            if (owned()) {
              const failure = transcodeSessionLimitError(error) ?? partyNoStreamError(error) ?? error
              if (!requestSignal.aborted) setError(
                failure instanceof Error
                  ? failure.message
                  : 'Presentation selection failed.'
              )
              if (restore) {
                const recover = async () => {
                  assertRecoveryOwned()
                  try {
                    if (presentationSessionId) {
                      await retirePresentationSession(presentationSessionId)
                      assertRecoveryOwned()
                    }
                    await refresh(true, revision)
                  } catch (recoveryError) {
                    assertRecoveryOwned()
                    throw recoveryError
                  }
                }
                if (presentationSessionId && presentationCancellationError) {
                  retryPresentationRecovery = recover
                } else {
                  try {
                    await recover()
                  } catch (recoveryError) {
                    if (owned()) retryPresentationRecovery = recover
                    throw recoveryError
                  }
                }
              }
            }
          }
          assertRecoveryOwned()
          throw error
        }
      }
      try {
        await enqueuePresentationMutation(mutate)
      } catch (error) {
        // A change that ended before replacing the picture, such as one aborted in the queue,
        // ends the wait it began; a newer change has taken the wait over from it.
        endWaiting(wait)
        throw error
      }
    }

    subtitleCommandRef.current = async (id, persist, rendererSupported = true, offsetMs = subtitleTimingOffset, callerSignal, expectedRevision) => {
      const requestSignal = callerSignal ? AbortSignal.any([abort.signal, callerSignal]) : abort.signal
      requestSignal.throwIfAborted()
      subtitleRequestSignal = requestSignal
      assertTimingOffset(offsetMs)
      if (!expectedRevision) {
        subtitleTimingOffset = offsetMs
        subtitleOffset.setOffset(offsetMs)
        subtitleRenderer.setClock(mediaStart, offsetMs)
      }
      if (persist) assertPresentationAvailable()
      const selectionRevision = ++subtitleSelectionRevision
      const presentAttachment = attachmentRevision
      try {
        setSettings((current) => ({ ...current, subtitle: id, subtitleOffsetMs: subtitleTimingOffset }))
        const wasBurnedIn = !subtitleRendererSupported
        subtitlePreference = id
        subtitleSourceRevision = expectedRevision
        const track = informationRef.current?.subtitleTracks.find((item) => item.key === id)
        if (id !== 'off' && !track && informationRef.current) throw new Error('Subtitle track is unavailable.')
        subtitleInventoryIdentity = JSON.stringify(informationRef.current?.subtitleTracks ?? [])
        subtitleRendererSupported = rendererSupported && (!track || track.isText)
        const rebuildPresentation = wasBurnedIn || !subtitleRendererSupported
        const failureRevision = subtitleFailureRevision
        if (!expectedRevision || subtitleRendererSupported) {
          await subtitleRenderer.select(videoId, track ?? null, informationRef.current?.subtitleFonts, informationRef.current?.subtitleTracks, subtitleRendererSupported, requestSignal, expectedRevision)
        }
        requestSignal.throwIfAborted()
        if (selectionRevision !== subtitleSelectionRevision || abort.signal.aborted) return
        if (expectedRevision) {
          subtitleTimingOffset = offsetMs
          subtitleOffset.setOffset(offsetMs)
          subtitleRenderer.setClock(mediaStart, offsetMs)
        }
        if (failureRevision !== subtitleFailureRevision) {
          await subtitleFallback
        } else if (rebuildPresentation && (snapshot || pendingPresentationMutations > 0)) {
          await changePresentation({}, requestSignal, selectionRevision)
        } else if (!snapshot && (pendingRefreshes > 0 || startingRefreshes === 0)) {
          // This choice superseded the start, which may have returned while the file loaded.
          delivery = null
          await refresh(true, undefined, requestSignal)
        }
        requestSignal.throwIfAborted()
        if (selectionRevision !== subtitleSelectionRevision) return
        rememberSubtitle()
        const persistFor = persist ? episode.current : undefined
        if (persistFor) {
          await prepareSubtitles(requestSignal)
          subtitleSaves = subtitleSaves.then(async () => {
            requestSignal.throwIfAborted()
            if (selectionRevision !== subtitleSelectionRevision || abort.signal.aborted) return
            const saved = await saveSeriesSubtitlePreference(
              { videoId, episodeId: persistFor }, id === 'off' ? null : id, subtitleVersion, requestSignal
            )
            subtitleVersion = saved.version
          }).catch((error: unknown) => {
            if (!abort.signal.aborted) setError(error instanceof Error ? error.message : 'Subtitle preference could not be saved.')
          })
          await subtitleSaves
        }
        attachmentControls?.refreshSubtitles()
        subtitleOffset.refresh()
        setSettings((current) => ({ ...current, subtitle: id, subtitleOffsetMs: subtitleTimingOffset }))
      } catch (error) {
        if ((requestSignal.aborted || expectedRevision || error instanceof SubtitleRevisionError) && !abort.signal.aborted && selectionRevision === subtitleSelectionRevision) {
          subtitlePreference = acceptedSubtitle.preference
          subtitleRendererSupported = acceptedSubtitle.rendererSupported
          subtitleTimingOffset = acceptedSubtitle.offsetMs
          subtitleSourceRevision = acceptedSubtitle.revision
          subtitleOffset.setOffset(subtitleTimingOffset)
          subtitleRenderer.setClock(mediaStart, subtitleTimingOffset)
          const previous = informationRef.current?.subtitleTracks.find((item) => item.key === subtitlePreference)
          // A refused choice left the present track in place, unless its stream has been replaced since.
          if ((!expectedRevision && !(error instanceof SubtitleRevisionError)) || presentAttachment !== attachmentRevision) subtitleRenderer.select(
            videoId, previous ?? null, informationRef.current?.subtitleFonts,
            informationRef.current?.subtitleTracks, subtitleRendererSupported
          ).catch((failure: unknown) => {
            if (!abort.signal.aborted) setError(failure instanceof Error ? failure.message : String(failure))
          })
          setSettings((current) => ({ ...current, subtitle: subtitlePreference ?? 'off', subtitleOffsetMs: subtitleTimingOffset }))
        }
        if (!snapshot && startingRefreshes === 0 && !abort.signal.aborted && selectionRevision === subtitleSelectionRevision) {
          delivery = null
          refresh(true).catch(() => fail())
        }
        throw error
      } finally {
        if (subtitleRequestSignal === requestSignal) subtitleRequestSignal = abort.signal
      }
    }

    hydrateSubtitlesRef.current = async () => {
      const inventory = informationRef.current?.subtitleTracks
      if (!inventory?.length) return
      attachmentControls?.releaseSubtitles?.()
      const identity = JSON.stringify(inventory)
      if (identity === subtitleInventoryIdentity) return
      if (subtitlePreference !== undefined) {
        subtitleInventoryIdentity = identity
        await subtitleCommandRef.current?.(
          subtitlePreference, false, subtitleRendererSupported, subtitleTimingOffset,
          undefined, subtitleSourceRevision
        )
        return
      }
      const preferences = await readPreferences(abort.signal)
      if (abort.signal.aborted || subtitlePreference !== undefined) return
      subtitleInventoryIdentity = identity
      subtitleVersion = preferences.version
      const key = preferences.effectiveTrackKey ?? 'off'
      if (callbacks.current.onSubtitleSelection) callbacks.current.onSubtitleSelection(key, false)
      else await subtitleCommandRef.current?.(key, false)
    }

    presentationRef.current = {
      setQuality: async (id) => {
        if (!isQualityPreference(id)) {
          throw new Error('Quality selection is invalid.')
        }
        await changePresentation({ quality: id })
      },
      setSubtitle: (id) => {
        subtitleCommandRef.current?.(id, true).catch((error: unknown) => {
          if (error instanceof DOMException && error.name === 'AbortError') return
          if (!abort.signal.aborted) setError(error instanceof Error ? error.message : String(error))
        })
      },
      setSubtitleAppearance: (size, background) => {
        subtitleRenderer.setAppearance(size, background)
        setSettings((current) => ({ ...current, subtitleSize: size, subtitleBackground: background }))
      },
      setSubtitleOffset: (ms) => {
        assertPresentationAvailable()
        subtitleOffset.setOffset(ms)
        subtitleTimingOffset = ms
        if (subtitleRendererSupported) rememberSubtitle()
        if (!subtitleRendererSupported) {
          changePresentation({}, abort.signal, subtitleSelectionRevision)
            .catch((error: unknown) => setError(String(error)))
        }
        subtitleRenderer.setClock(mediaStart, ms)
        setSettings((current) => ({ ...current, subtitleOffsetMs: ms }))
      },
      setAudio: async (index, offsetMs) => {
        assertTimingOffset(offsetMs)
        if (index !== null && (!Number.isInteger(index) || index < 0)) {
          throw new Error('Audio track is invalid.')
        }
        await changePresentation({
          audioStreamIndex: index,
          audioOffsetMs: offsetMs
        })
      }
    }
    executionRef.current = execution
    // A page that goes away ends its stream: a closed tab, a reload or another site plays nothing.
    const release = new TranscodeSessionRelease()
    window.addEventListener('pagehide', fence)
    refresh(true).catch(() => fail())
    const timer = window.setInterval(() => {
      release.track(presentationSessionId ?? snapshot?.sessionId ?? null)
      if (recoveryFenced.current || stopping) return
      viewingTick()
      settleWaiting()
      if (retryPresentationRecovery && pendingPresentationMutations === 0) {
        const recover = retryPresentationRecovery
        retryPresentationRecovery = null
        enqueuePresentationMutation(recover).catch((error: unknown) => {
          if (error instanceof DOMException && error.name === 'AbortError') return
          retryPresentationRecovery = recover
          setError(
            error instanceof Error
              ? error.message
              : 'Presentation recovery failed.'
          )
        })
        return
      }
      const buffered = video.buffered
      const bufferedUntil = buffered.length
        ? mediaStart + buffered.end(buffered.length - 1)
        : 0
      setSettings((current) =>
        current.bufferedUntil === bufferedUntil
          ? current
          : { ...current, bufferedUntil }
      )
      if (
        snapshot?.sessionId === null &&
        recoveryPosition === null &&
        (!attachedCapability || Date.now() < attachedCapability.renewAt)
      )
        return
      control('progress')
      restorePendingLoad()
      refresh().catch(() => fail())
    }, 1000)
    const cleanup = () => {
      if (abort.signal.aborted) return
      window.clearInterval(timer)
      window.removeEventListener('pagehide', fence)
      // A fenced player stops because its page lost the playback session, which may still recover
      // the stream; a page that goes away before that ends it.
      if (recoveryFenced.current) release.keep()
      else release.dispose()
      statusReconciliation = null
      cancelSeekReconciliation()
      canonicalSeekRecovery = null
      seekChain = null
      clearSourceSeek()
      presentationRevision++
      subtitleRenderer.dispose()
      subtitleOffset.dispose()
      hydrateSubtitlesRef.current = null
      subtitleCommandRef.current = null
      presentationRef.current = null
      endStall()
      endWaiting()
      abort.abort()
      attachmentRevision++
      disposeAttachment?.()
      disposeAttachment = null
      pauseVideo()
      video.src = ''
      unregisterNativeReceiver()
      if (videoRef.current === video) videoRef.current = null
      video.remove()
      if (seekRef.current === seek) seekRef.current = null
      if (playRef.current === requestPlay) playRef.current = null
      if (pauseRef.current === requestPause) pauseRef.current = null
      if (executionRef.current === execution) executionRef.current = null
      if (cleanupRef.current === cleanup) cleanupRef.current = null
    }
    cleanupRef.current = cleanup
    return cleanup
  }, [videoId, hasEpisode, containerRef, autoPlay, coordinated, recoverySupported, party])

  useEffect(() => {
    if (!information.data) return
    hydrateSubtitlesRef.current?.().catch((error: unknown) => {
      if (!(error instanceof DOMException && error.name === 'AbortError'))
        setError(error instanceof Error ? error.message : 'Subtitle preferences could not be loaded.')
    })
  }, [information.data])

  const selectSubtitle = useCallback((
    id: string,
    persist = false,
    rendererSupported = true,
    offsetMs?: number,
    signal?: AbortSignal,
    expectedRevision?: string
  ) => subtitleCommandRef.current?.(id, persist, rendererSupported, offsetMs, signal, expectedRevision)
    ?? Promise.reject(new Error('Video presentation is unavailable.')), [])

  const play = useCallback(() => {
    playRef.current?.()
  }, [])
  const pause = useCallback(() => {
    pauseRef.current?.()
  }, [])
  const seekTo = useCallback((time: number) => {
    seekRef.current?.(time)
  }, [])
  const destroy = useCallback(() => {
    cleanupRef.current?.()
  }, [])
  const [execution] = useState<VideoExecution>(() => ({
    localRecovery: {
      get eligible() {
        return (
          executionRef.current?.localRecovery.eligible ??
          (recoverySupported && coordinated)
        )
      },
      fence: () => {
        recoveryFenced.current = true
        const current = executionRef.current
        return current
          ? current.localRecovery.fence()
          : recoverySupported && coordinated
            ? { observedState: 'stopped', position: 0 }
            : null
      },
      rearmAfterRegistration: () => {
        recoveryFenced.current = false
        executionRef.current?.localRecovery.rearmAfterRegistration()
      }
    },
    ready: (signal) =>
      executionRef.current?.ready(signal) ??
      Promise.reject(new Error('Video runtime is unavailable.')),
    prepare: (position, playing, signal) =>
      executionRef.current?.prepare(position, playing, signal) ??
      Promise.reject(new Error('Video runtime is unavailable.')),
    execute: (action, value, signal) =>
      executionRef.current?.execute(action, value, signal) ??
      Promise.reject(new Error('Video runtime is unavailable.')),
    quiesce: (signal) =>
      executionRef.current?.quiesce(signal) ??
      Promise.resolve({ observedState: 'stopped', position: 0 }),
    release: (signal) =>
      executionRef.current?.release(signal) ??
      Promise.resolve({ observedState: 'stopped', position: 0 }),
    observe: () =>
      executionRef.current?.observe() ?? {
        observedState: 'stopped',
        position: 0
      }
  }))
  const [presentationCommands] = useState<VideoPresentationCommands>(() => {
    const current = () => {
      if (!presentationRef.current)
        throw new Error('Video presentation is unavailable.')
      return presentationRef.current
    }
    return {
      setQuality: (id) => current().setQuality(id),
      setSubtitle: (id) => current().setSubtitle(id),
      setSubtitleOffset: (ms) => current().setSubtitleOffset(ms),
      setSubtitleAppearance: (size, background) => current().setSubtitleAppearance?.(size, background),
      setAudio: (index, offsetMs) => current().setAudio(index, offsetMs)
    }
  })
  const resolvedSettings = useMemo(() => information.data ? {
    ...settings,
    subtitles: information.data.subtitleTracks.map((track) => ({
        id: track.key,
        label: subtitleTrackLabel(track)
      }))
  } : settings, [information.data, settings])
  return {
    execution,
    play,
    pause,
    seekTo,
    destroy,
    state,
    error,
    duration,
    currentTime,
    pendingSeekPosition,
    settings: resolvedSettings,
    presentationCommands,
    selectSubtitle
  }
}
