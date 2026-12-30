import styled from 'styled-components'
import { useEffect, useRef, useState } from 'react'
import { Dialog as DialogPrimitive } from 'radix-ui'
import {
  X,
  Play,
  Pause,
  Square,
  RotateCcw,
  RotateCw,
  Volume2,
  VolumeX,
  Maximize,
  Settings2,
  ListVideo,
  Disc3,
  PanelTop
} from 'lucide-react'
import { PartyInviteButton } from '@/features/party/components/PartyInviteButton'
import type { PartyPlayback } from '@/features/party/services/party-entry'
import { Button } from '@/shared/components/ui/button'
import { Dialog } from '@/shared/components/ui/dialog'
import { Slider } from '@/shared/components/ui/slider'
import {
  PlaybackIntentRefused,
  requestPlayback,
  VOLUME_REPORT_WAIT_MS,
  type PlaybackIntent
} from '@/features/session/services/playback-execution'
import { useTvEpisodeShow } from '@/shared/api-client/gen/endpoints'
import { usePlaybackSession } from '@/features/session/hooks/use-playback-session'
import { PlaybackDestinationSelector } from '@/features/session/components/PlaybackDestinationSelector'
import { UnansweredDevice } from '@/features/session/components/UnansweredDevice'
import { UNCONFIRMED_PLAYBACK_REFUSAL } from '@/features/session/services/playback-status'
import { useVideoPresentation } from '../stores/video-presentation-store'
import { requestVideoPlayback } from '../services/video-playback'
import { skipVideo } from '../services/video-skip'
import { useVideoPresentationError } from '../hooks/use-video-presentation-error'
import { activeIntroSegment, useVideoIntroSegments } from '../hooks/use-video-intro-segments'
import { useVideoPlaybackInformation } from '../hooks/use-video-playback-information'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { CinemaButton } from './CinemaControls'
import { formatVideoTime } from '../utils/video-time'
import { CinemaSettings } from './CinemaSettings'
import { CinemaTimeline } from './CinemaTimeline'
import { EpisodeAutoplayNotice } from './EpisodeAutoplayNotice'
import { PlaybackWaitingScreen } from './PlaybackWaitingScreen'
import type { DiscMenuKey } from '../api/disc-menu-api'

const Overlay = styled(DialogPrimitive.Content)`
  position: fixed;
  inset: 0;
  z-index: 50;
  display: flex;
  flex-direction: column;
  background: black;
  color: var(--color-foreground);
  outline: none;
  overflow: hidden;
  [data-cinema-chrome] {
    opacity: 1;
    transition: opacity 100ms ease-out;
  }
  &[data-idle='true'] {
    cursor: none;
  }
  &[data-idle='true'] [data-cinema-chrome] {
    position: absolute;
    opacity: 0;
    pointer-events: none;
  }
  @media (prefers-reduced-motion: reduce) {
    [data-cinema-chrome] {
      transition: none;
    }
  }
`
const Header = styled.header`
  position: relative;
  inset: 0 0 auto;
  z-index: 2;
  flex-shrink: 0;
  display: flex;
  align-items: center;
  gap: var(--space-md);
  background: var(--color-card);
  border-bottom: 1px solid var(--color-border);
  padding: var(--space-sm) var(--space-md);
`
const ResumeControls = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
`
const MovieTitle = styled(ContentText)`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  min-width: 0;
`
const VideoContainer = styled.div`
  position: relative;
  display: flex;
  flex: 1;
  min-width: 0;
  min-height: 0;
  align-items: center;
  justify-content: center;
  > div {
    position: absolute;
    inset: 0;
  }
  video {
    display: block;
    width: 100%;
    height: 100%;
    object-fit: contain;
  }
  [role='status'] {
    padding: var(--space-lg);
    ${textRole('body')}
    color: var(--color-muted-foreground);
    background: var(--color-card);
  }
`
const Console = styled.footer`
  position: relative;
  inset: auto 0 0;
  z-index: 2;
  flex-shrink: 0;
  padding: var(--space-sm) var(--space-lg);
  border-top: 1px solid var(--color-border);
  background: var(--color-card);
  @media (max-width: 640px) {
    padding: var(--space-sm);
  }
`
const Row = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: var(--space-sm);
`
const Readout = styled.div`
  display: flex;
  justify-content: space-between;
  gap: var(--space-md);
  ${textRole('timecode')}
  color: var(--color-muted-foreground);
  span:first-child {
    ${textRole('caption')}
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
  span:last-child {
    flex-shrink: 0;
  }
`
const VolumeWrap = styled.div`
  display: flex;
  width: 5rem;
  align-items: center;
`
const Panel = styled.section`
  position: absolute;
  right: var(--space-md);
  bottom: 100%;
  width: min(26rem, calc(100vw - 2rem));
  max-height: calc(100dvh - 15rem);
  overflow-y: auto;
  padding: var(--space-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background: var(--color-popover);
  color: var(--color-popover-foreground);
  h2 {
    ${textRole('subtitle')}
    margin: 0 0 var(--space-md);
  }
  p {
    ${textRole('body')}
  }
`
const PopupPlane = styled.img`
  position: absolute;
  inset: 0;
  z-index: 1;
  width: 100%;
  height: 100%;
  object-fit: contain;
  pointer-events: none;
`
const Notice = styled.p`
  ${textRole('caption')}
  margin: var(--space-sm) 0;
  color: var(--color-foreground);
`
const ErrorRow = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
`

interface MoviePlayerOverlayProps {
  title: string
  videoId: string
  sourceDuration?: number
  startSeconds?: number
  /** The title's artwork, shown while it starts from the beginning: a backdrop or an episode still. */
  artwork?: string | null
  onClose: () => void
  /**
   * Called as the viewer asks to close, before the stop: a Play that has not started gives up
   * first, because the session runs requests in order and its load would hold the stop back.
   */
  onLeave?: () => void
  /**
   * Offered while a title a disc menu started plays. It takes the viewer's position to the disc's
   * menu and answers whether it did; the player then closes.
   */
  onDiscMenu?: (position: number) => boolean
  /** Offered while a Blu-ray title a disc menu started plays: its pop-up menu over the title. */
  discPopup?: DiscPopupControls
  /** Shown while a title a disc menu started plays but that menu stopped working. */
  discNotice?: string
}

export interface DiscPopupControls {
  /** The open pop-up menu's image, drawn over the playing title, or null while none is open. */
  image: Blob | null
  /** Opens the pop-up at the viewer's position, or closes the open one. */
  toggle: (position: number) => boolean
  /** Moves the pop-up's selection or activates it while it is open. */
  key: (key: DiscMenuKey) => void
}

const POPUP_KEYS: ReadonlyMap<string, DiscMenuKey> = new Map([
  ['arrowup', 'up'],
  ['arrowdown', 'down'],
  ['arrowleft', 'left'],
  ['arrowright', 'right'],
  ['enter', 'enter']
])

/** The pop-up menu plane, through an object URL that lives as long as the plane shows it. */
function DiscPopupImage({ blob }: { blob: Blob }) {
  const ref = useRef<HTMLImageElement>(null)

  useEffect(() => {
    const element = ref.current

    if (!element) {
      return
    }

    const url = URL.createObjectURL(blob)
    element.src = url

    return () => URL.revokeObjectURL(url)
  }, [blob])

  return <PopupPlane ref={ref} alt="" aria-hidden data-disc-popup />
}

function remotePlaybackStatus(
  connected: boolean,
  preparing: boolean,
  playing: boolean
) {
  if (!connected) {
    return 'Connection lost. Playback may still be active.'
  }
  if (preparing) {
    return 'Preparing video playback…'
  }
  if (playing) {
    return 'Playing on the selected destination'
  }
  return 'Paused on the selected destination'
}

interface EpisodePresentation {
  generation: string
  episodeId: string
  advanced: boolean
  videoId: string
}

function useAdvancedEpisode(
  snapshot: ReturnType<typeof usePlaybackSession>['snapshot'],
  initialVideoId: string
) {
  const [state, setState] = useState<{ initialVideoId: string; episode: EpisodePresentation }>()
  const remembered = state?.initialVideoId === initialVideoId ? state.episode : undefined
  const media = snapshot?.media
  const viewing = snapshot?.viewing
  let episode = remembered
  if (viewing?.generation && media?.kind === 'video' && media.viewing?.titleKind === 'episode' &&
    viewing.generation !== remembered?.generation) {
    const matchesCurrent = remembered
      ? media.publicId === remembered.videoId && media.viewing.titleId === remembered.episodeId
      : media.publicId === initialVideoId
    const follows = remembered && viewing.previousGeneration === remembered.generation
    if (matchesCurrent || follows) {
      episode = { generation: viewing.generation, episodeId: media.viewing.titleId, videoId: media.publicId, advanced: Boolean(remembered?.advanced || follows) }
      setState({ initialVideoId, episode })
    }
  }

  return episode
}

export function MoviePlayerOverlay({
  title,
  videoId: initialVideoId,
  sourceDuration: initialSourceDuration = 0,
  startSeconds = 0,
  artwork,
  onClose,
  onLeave,
  onDiscMenu,
  discPopup,
  discNotice
}: MoviePlayerOverlayProps) {
  const overlayRef = useRef<HTMLDivElement>(null)
  const containerRef = useRef<HTMLDivElement>(null)
  const restoreFocus = useRef<HTMLElement | null>(null)
  const lastVolume = useRef(1)
  const playButton = useRef<HTMLButtonElement>(null)
  const cancelledVolume = useRef(false)
  const [volumeDraft, setVolumeDraft] = useState<{
    scope: string
    value: number
    /** Requested from the player, which has not reported it yet. */
    sent?: true
  } | null>(null)
  const [dismissedResume, setDismissedResume] = useState<string | null>(null)
  const [panel, setPanel] = useState<'settings' | 'chapters' | null>(null)
  const [skippingIntro, setSkippingIntro] = useState(false)
  const [idle, setIdle] = useState(false)
  const [fullscreenActive, setFullscreenActive] = useState(false)
  const [focused, setFocused] = useState(false)
  const [activity, setActivity] = useState(0)
  const { snapshot, endpoint, connected } = usePlaybackSession()
  const episodePresentation = useAdvancedEpisode(snapshot, initialVideoId)
  const videoId = episodePresentation?.videoId ?? initialVideoId
  const advancedEpisodeId = episodePresentation?.advanced ? episodePresentation.episodeId : undefined
  const advancedEpisodeQuery = useTvEpisodeShow(advancedEpisodeId ?? '', { query: { enabled: advancedEpisodeId !== undefined } })
  const advancedEpisode = advancedEpisodeId ? advancedEpisodeQuery.data?.data : undefined
  // An episode the player advanced to starts on its own still, never on the first title's artwork.
  const startArtwork = advancedEpisodeId ? advancedEpisode?.stillUrl ?? null : artwork
  const shownTitle = advancedEpisodeId ? advancedEpisode?.name ?? 'Episode' : title
  // The operating system's media controls show the video while this tab plays it.
  useEffect(() => {
    useVideoPresentation.getState().publish({ presented: { videoId, title: shownTitle, artwork: startArtwork ?? null } })
  }, [videoId, shownTitle, startArtwork])
  useEffect(() => () => useVideoPresentation.getState().publish({ presented: null }), [])
  const showingEpisode = episodePresentation !== undefined
  const resumedAt = episodePresentation?.advanced ? 0 : startSeconds
  const resumeScope = `${videoId}:${resumedAt}:${title}`
  const episodeCountdown = useVideoPresentation((state) => state.episodeCountdown)
  const host = useVideoPresentation((state) => state.host)
  const localTime = useVideoPresentation((state) => state.currentTime)
  const localDuration = useVideoPresentation((state) => state.duration)
  const buffered = useVideoPresentation((state) => state.bufferedUntil)
  const pendingSeekPosition = useVideoPresentation(
    (state) => state.pendingSeekPosition
  )
  const localVideoId = useVideoPresentation((state) => state.videoId)
  const waiting = useVideoPresentation((state) => state.waiting)
  const presentationState = useVideoPresentation((state) => state.state)
  const error = useVideoPresentationError(snapshot)
  const retryLoad = useRef<AbortController | null>(null)
  const positionBeforeError = useRef(0)
  const information = useVideoPlaybackInformation(videoId)
  const local =
    !!endpoint && snapshot?.activeIncarnationId === endpoint.incarnationId
  // This tab plays once it is the active destination, and during a start once it is the target of
  // the transfer in progress.
  const playsHere = !!endpoint && (local || snapshot?.transfer?.targetIncarnationId === endpoint.incarnationId)
  // A Play's own start is on its way to the session, which names no destination yet; the load
  // then transfers playback to this tab.
  const startsHere = !!endpoint && waiting?.cause === 'start' && !waiting.joined &&
    !snapshot?.activeIncarnationId && !snapshot?.transfer
  const shownWait = waiting && (playsHere || startsHere) && !error ? waiting : null
  const waitingShown = shownWait !== null
  const selected =
    snapshot?.media?.kind === 'video' && snapshot.media.publicId === videoId
  const currentTime =
    local && localVideoId === videoId
      ? localTime
      : selected
        ? snapshot.position
        : 0
  const episodeId = selected && snapshot?.media?.viewing?.titleKind === 'episode'
    ? snapshot.media.viewing.titleId
    : undefined
  const intros = useVideoIntroSegments(videoId, episodeId)
  const catalogDuration = videoId === initialVideoId
    ? initialSourceDuration
    : advancedEpisode?.videos.find(video => video.publicId === videoId)?.duration ?? 0
  // The player reports no duration until its stream has loaded.
  const duration = (local && localVideoId === videoId ? localDuration : 0) || catalogDuration
  const intro = activeIntroSegment(intros.data, currentTime, duration)
  const displayedTime = shownWait?.target ?? (local ? pendingSeekPosition : null) ?? currentTime
  useEffect(() => {
    if (!error) positionBeforeError.current = displayedTime
  }, [error, displayedTime])
  useEffect(() => () => retryLoad.current?.abort(), [])
  const viewing = selected ? snapshot.media?.viewing : undefined
  const canRetry = Boolean(viewing && error && presentationState === 'error')
  const retry = () => {
    if (!viewing || !error) return
    const position = positionBeforeError.current
    const presentation = useVideoPresentation.getState()
    presentation.dismissError(error)
    presentation.beginWaiting('start', position > 0 ? position : null)
    const wait = useVideoPresentation.getState().waiting?.startedAt
    retryLoad.current?.abort()
    const abandon = (retryLoad.current = new AbortController()).signal
    requestVideoPlayback(
      { titleKind: viewing.titleKind, titleId: viewing.titleId, videoId, startSeconds: position },
      { abandon }
    ).catch((reason: unknown) => {
      if (abandon.aborted) return
      if (wait !== undefined) useVideoPresentation.getState().abandonWaiting(wait)
      useVideoPresentation.getState().reportError(reason)
    })
  }
  const sprite = information.data?.preview
  const preview = sprite && sprite.count > 0 && information.previewUrl
    ? { sprite, url: information.previewUrl }
    : null
  const chapter = information.data?.chapters.find(
    (item) => currentTime >= item.start && currentTime < item.end
  )
  const destination = snapshot?.destinations.find(
    (item) => item.destinationId === snapshot.activeDestinationId
  )
  const volumeSupported = destination?.capabilities.includes('volume') ?? false
  const volumeScope = `${videoId}:${destination?.incarnationId ?? ''}`
  const volume = Math.max(
    0,
    Math.min(
      1,
      volumeDraft?.scope === volumeScope
        ? volumeDraft.value
        : (destination?.observedVolume ?? 1)
    )
  )
  // The session learns only from an answer or a report that this tab's player plays or stands, so
  // the toggle asks the player itself. A player that waits or has yet to begin says neither, and
  // the toggle follows the state the viewer asked for.
  const ownState = playsHere && localVideoId === videoId ? presentationState : null
  const playbackState = shownWait || ownState === 'preparing' || ownState === 'loaded'
    ? snapshot?.desiredState
    : ownState === 'playing' || ownState === 'paused' ? ownState : snapshot?.observedState
  const playing = selected && playbackState === 'playing'
  const disabled = !connected || !selected
  const submit = (intent: PlaybackIntent) =>
    requestPlayback(intent).catch(useVideoPresentation.getState().reportError)
  const skipTo = async (target: number, intent: PlaybackIntent = { action: 'seek', position: target }) => {
    if (playsHere || startsHere) return skipVideo(target, intent)
    await requestPlayback(intent).catch((reason: unknown) => {
      if (!(reason instanceof PlaybackIntentRefused)) throw reason
    })
  }
  const seekTo = (position: number) =>
    skipTo(Math.max(0, duration > 0 ? Math.min(duration, position) : position)).catch(useVideoPresentation.getState().reportError)
  const wake = () => {
    setIdle(false)
    setActivity((value) => value + 1)
  }
  const close = async () => {
    retryLoad.current?.abort()
    onLeave?.()
    if (endpoint) {
      try {
        await requestPlayback({
          action: 'stop-local-video',
          incarnationId: endpoint.incarnationId,
          videoId
        })
      } catch (reason) {
        useVideoPresentation.getState().reportError(reason)
        return
      }
    }
    onClose()
  }
  const fullscreen = async () => {
    try {
      if (document.fullscreenElement) await document.exitFullscreen()
      else if (document.documentElement.requestFullscreen)
        await document.documentElement.requestFullscreen()
      else throw new Error('Fullscreen is unavailable in this browser.')
    } catch (reason) {
      useVideoPresentation.getState().reportError(reason)
    }
  }
  const requestVolume = (value: number) => {
    const requested = { scope: volumeScope, value, sent: true } as const
    setVolumeDraft(requested)
    requestPlayback({ action: 'volume', volume: value }).catch((reason: unknown) => {
      setVolumeDraft(current => current === requested ? null : current)
      useVideoPresentation.getState().reportError(reason)
    })
  }
  const mute = () => {
    if (volume > 0) lastVolume.current = volume
    requestVolume(volume > 0 ? 0 : lastVolume.current)
  }
  useEffect(() => {
    if (!volumeDraft?.sent) return
    const wait = setTimeout(() => setVolumeDraft(null), VOLUME_REPORT_WAIT_MS)
    return () => clearTimeout(wait)
  }, [volumeDraft])

  useEffect(() => {
    if (!local || localVideoId !== videoId || !host || !containerRef.current)
      return
    const parking = host.parentElement
    containerRef.current.appendChild(host)
    const presentation = useVideoPresentation.getState()
    if (showingEpisode) presentation.publish({ cinemaAttached: true })
    return () => {
      parking?.appendChild(host)
      if (showingEpisode) presentation.publish({ cinemaAttached: false })
    }
  }, [local, localVideoId, videoId, host, showingEpisode])

  useEffect(() => {
    if (!playing || focused || panel || error || !connected || waitingShown) return
    const timer = setTimeout(() => setIdle(true), 3000)
    return () => clearTimeout(timer)
  }, [playing, focused, panel, error, connected, waitingShown, activity])

  useEffect(() => {
    const updateFullscreen = () => {
      setFullscreenActive(
        document.fullscreenElement === document.documentElement
      )
    }
    document.addEventListener('fullscreenchange', updateFullscreen)
    return () =>
      document.removeEventListener('fullscreenchange', updateFullscreen)
  }, [])

  // A watch party starts from this video at the viewer's position. Once it runs, the overlay
  // closes without the stop request, which the party's controller would take as a step out.
  const partyPlayback = (): PartyPlayback | null => selected
    ? {
        current: episodeId === undefined
          ? { type: 'video', id: videoId }
          : { type: 'episode', id: episodeId, videoId },
        position: displayedTime
      }
    : null
  const leaveForParty = () => {
    retryLoad.current?.abort()
    onLeave?.()
    onClose()
  }
  // A title a disc menu started plays inside the disc's session, which a party cannot take over.
  const discTitle = onDiscMenu !== undefined || discPopup !== undefined || discNotice !== undefined
  const showResume = resumedAt > 0 && dismissedResume !== resumeScope
  const startOver = () => {
    skipTo(0)
      .then(() => setDismissedResume(resumeScope))
      .catch(useVideoPresentation.getState().reportError)
  }
  const countdown = local && selected && connected && !snapshot?.transfer &&
    episodeCountdown?.generation === snapshot?.viewing?.generation ? episodeCountdown : null
  const hidden = idle && playing && !countdown && !intro && !focused && !panel && !error && connected && !waitingShown
  return (
    <Dialog open>
      <Overlay
        ref={overlayRef}
        data-idle={hidden}
        aria-describedby={undefined}
        onOpenAutoFocus={(event) => {
          restoreFocus.current =
            document.activeElement instanceof HTMLElement
              ? document.activeElement
              : null
          event.preventDefault()
          overlayRef.current?.focus()
        }}
        onCloseAutoFocus={(event) => {
          event.preventDefault()
          restoreFocus.current?.focus()
        }}
        onEscapeKeyDown={(event) => {
          event.preventDefault()
          if (panel) setPanel(null)
          else if (!document.fullscreenElement) {
            close()
          }
        }}
        onPointerDownOutside={(event) => event.preventDefault()}
        onInteractOutside={(event) => event.preventDefault()}
        onPointerMove={wake}
        onPointerDown={wake}
        onFocusCapture={(event) => {
          setFocused(event.target !== event.currentTarget)
          wake()
        }}
        onBlurCapture={(event) => {
          if (!event.currentTarget.contains(event.relatedTarget))
            setFocused(false)
        }}
        onKeyDown={(event) => {
          wake()
          const target = event.target as HTMLElement
          if (
            event.altKey ||
            event.ctrlKey ||
            event.metaKey ||
            target.closest(
              'input, textarea, select, [contenteditable="true"], [role="slider"], [role="combobox"], [role="listbox"], [role="menu"], [data-cinema-panel]'
            )
          )
            return
          if (target.closest('button') && [' ', 'Enter'].includes(event.key))
            return
          const key = event.key.toLowerCase()
          if (
            [
              ' ',
              'k',
              'arrowleft',
              'arrowright',
              'arrowup',
              'arrowdown',
              'm',
              'f'
            ].includes(key)
          )
            event.preventDefault()
          const popupKey = discPopup?.image ? POPUP_KEYS.get(key) : undefined
          if (popupKey) {
            // An open pop-up menu takes the arrows and Enter from the player.
            event.preventDefault()
            discPopup?.key(popupKey)
            return
          }
          if (key === 'f') {
            fullscreen()
            return
          }
          if (disabled) return
          if (key === ' ' || key === 'k')
            submit({ action: playing ? 'pause' : 'play' })
          if (key === 'arrowleft') seekTo(displayedTime - 10)
          if (key === 'arrowright') seekTo(displayedTime + 10)
          if (key === 'm' && volumeSupported) mute()
          if ((key === 'arrowup' || key === 'arrowdown') && volumeSupported)
            requestVolume(
              Math.max(
                0,
                Math.min(1, volume + (key === 'arrowup' ? 0.05 : -0.05))
              )
            )
        }}
      >
        <Header data-cinema-chrome>
          <CinemaButton
            label="Back"
            onClick={() => {
              close()
            }}
          >
            <X size={20} />
          </CinemaButton>
          <DialogPrimitive.Title asChild>
            <MovieTitle textRole="body" text={shownTitle} />
          </DialogPrimitive.Title>
          {showResume ? (
            <ResumeControls aria-label="Playback resume">
              <ContentText textRole="caption" text={`Resumed at ${formatVideoTime(resumedAt)}`} element="span" />
              <Button variant="ghost" size="sm" disabled={disabled} onClick={startOver}>
                Start Over
              </Button>
              <CinemaButton label="Dismiss resume notice" onClick={() => setDismissedResume(resumeScope)}>
                <X size={16} />
              </CinemaButton>
            </ResumeControls>
          ) : null}
        </Header>
        <VideoContainer ref={containerRef}>
          {discPopup?.image ? <DiscPopupImage blob={discPopup.image} /> : null}
          {shownWait ? (
            <PlaybackWaitingScreen
              waiting={shownWait}
              artwork={startArtwork}
              preview={preview}
            />
          ) : null}
          {!local && !shownWait ? (
            <span role="status">
              {remotePlaybackStatus(
                connected,
                !selected || !!snapshot?.transfer,
                playing
              )}
            </span>
          ) : null}
        </VideoContainer>
        <Console data-cinema-chrome>
          {countdown ? <EpisodeAutoplayNotice countdown={countdown} /> : null}
          {intro ? (
            <Button
              disabled={disabled || skippingIntro || (local && pendingSeekPosition !== null)}
              onClick={async () => {
                setSkippingIntro(true)
                try {
                  await skipTo(intro.end, {
                    action: 'seek-intro',
                    position: intro.end,
                    expected: {
                      videoId,
                      viewing: snapshot?.media?.viewing ?? null,
                      destinationId: snapshot?.activeDestinationId ?? null,
                      incarnationId: snapshot?.activeIncarnationId ?? null
                    }
                  })
                } catch (reason) {
                  useVideoPresentation.getState().reportError(reason)
                } finally {
                  setSkippingIntro(false)
                }
              }}
            >
              Skip Intro
            </Button>
          ) : null}
          {panel ? (
            <Panel
              data-cinema-panel
              aria-label={panel === 'settings' ? 'Settings' : 'Chapters'}
            >
              <Row>
                <h2>{panel === 'settings' ? 'Settings' : 'Chapters'}</h2>
                <CinemaButton
                  label="Close panel"
                  onClick={() => setPanel(null)}
                >
                  <X size={18} />
                </CinemaButton>
              </Row>
              {panel === 'settings' ? (
                <CinemaSettings
                  information={information.data}
                  local={local && selected && connected}
                />
              ) : information.data?.chapters.length ? (
                information.data.chapters.map((item) => (
                  <Button
                    key={item.start}
                    aria-current={
                      currentTime >= item.start && currentTime < item.end
                        ? 'true'
                        : undefined
                    }
                    variant="ghost"
                    disabled={disabled}
                    onClick={() => {
                      seekTo(item.start)
                      setPanel(null)
                    }}
                  >
                    {formatVideoTime(item.start)} · {item.title}
                  </Button>
                ))
              ) : (
                <p>
                  {information.isPending
                    ? 'Loading chapters…'
                    : 'No chapters are available for this video.'}
                </p>
              )}
              {information.isError ? (
                <Notice role="status">
                  Video information could not be loaded.{' '}
                  <Button
                    variant="ghost"
                    size="sm"
                    onClick={() => {
                      information.refetch()
                    }}
                  >
                    Retry
                  </Button>
                </Notice>
              ) : null}
            </Panel>
          ) : null}
          <Readout>
            <span>{chapter?.title ?? title}</span>
            <span>
              {formatVideoTime(displayedTime)} / {formatVideoTime(duration)}
              {` · −${formatVideoTime(duration - displayedTime)} remaining`}
            </span>
          </Readout>
          <CinemaTimeline
            videoId={videoId}
            time={displayedTime}
            duration={duration}
            buffered={local ? (buffered ?? 0) : 0}
            disabled={disabled}
            information={information.data}
            previewUrl={information.previewUrl}
            onSeek={seekTo}
          />
          <Row>
            <CinemaButton
              label="Back 10 seconds (←)"
              disabled={disabled}
              onClick={() => seekTo(displayedTime - 10)}
            >
              <RotateCcw size={20} />
            </CinemaButton>
            <CinemaButton
              ref={playButton}
              label={playing ? 'Pause' : 'Play'}
              disabled={disabled}
              onClick={() => {
                submit({ action: playing ? 'pause' : 'play' })
              }}
            >
              {playing ? <Pause size={22} /> : <Play size={22} />}
            </CinemaButton>
            <CinemaButton
              label="Forward 10 seconds (→)"
              disabled={disabled}
              onClick={() => seekTo(displayedTime + 10)}
            >
              <RotateCw size={20} />
            </CinemaButton>
            <CinemaButton
              label="Stop"
              disabled={disabled}
              onClick={() => {
                submit({ action: 'stop' })
              }}
            >
              <Square size={18} />
            </CinemaButton>
            <CinemaButton
              label={volume ? 'Mute (M)' : 'Unmute (M)'}
              disabled={disabled || !volumeSupported}
              onClick={mute}
            >
              {volume ? <Volume2 size={20} /> : <VolumeX size={20} />}
            </CinemaButton>
            <VolumeWrap>
              <Slider
                key={volumeScope}
                aria-label="Video volume"
                aria-valuetext={`${Math.round(volume * 100)}%`}
                min={0}
                max={1}
                step={0.01}
                value={[volume]}
                disabled={disabled || !volumeSupported}
                onValueChange={([value]) =>
                  setVolumeDraft({ scope: volumeScope, value })
                }
                onValueCommit={([value]) => {
                  if (cancelledVolume.current) setVolumeDraft(null)
                  else requestVolume(value)
                }}
                onPointerDown={() => {
                  cancelledVolume.current = false
                }}
                onPointerCancel={() => {
                  cancelledVolume.current = true
                  setVolumeDraft(null)
                }}
                onKeyDown={() => {
                  cancelledVolume.current = false
                }}
              />
            </VolumeWrap>
            <PlaybackDestinationSelector />
            {!discTitle && (
              <PartyInviteButton
                kind="watch_party"
                playback={partyPlayback}
                iconSize={20}
                onEntered={leaveForParty}
              />
            )}
            {discPopup ? (
              <CinemaButton
                label={discPopup.image ? 'Close pop-up menu' : 'Pop-up menu'}
                aria-pressed={discPopup.image !== null}
                onClick={() => {
                  discPopup.toggle(displayedTime)
                }}
              >
                <PanelTop size={20} />
              </CinemaButton>
            ) : null}
            {onDiscMenu ? (
              <CinemaButton
                label="Disc menu"
                onClick={() => {
                  if (onDiscMenu(displayedTime)) close()
                }}
              >
                <Disc3 size={20} />
              </CinemaButton>
            ) : null}
            <CinemaButton
              label="Chapters"
              aria-expanded={panel === 'chapters'}
              onClick={() => {
                wake()
                setPanel(panel === 'chapters' ? null : 'chapters')
              }}
            >
              <ListVideo size={20} />
            </CinemaButton>
            <CinemaButton
              label="Settings"
              aria-expanded={panel === 'settings'}
              onClick={() => {
                wake()
                setPanel(panel === 'settings' ? null : 'settings')
              }}
            >
              <Settings2 size={20} />
            </CinemaButton>
            <CinemaButton
              label={
                fullscreenActive ? 'Exit fullscreen (F)' : 'Fullscreen (F)'
              }
              onClick={() => {
                fullscreen()
              }}
            >
              <Maximize size={20} />
            </CinemaButton>
          </Row>
          {error && error !== UNCONFIRMED_PLAYBACK_REFUSAL ? (
            <ErrorRow>
              <Notice role="alert">{error}</Notice>
              {canRetry ? <Button variant="secondary" size="sm" onClick={retry}>Retry</Button> : null}
            </ErrorRow>
          ) : null}
          <UnansweredDevice playButton={playButton} />
          {discNotice ? <Notice role="status">{discNotice}</Notice> : null}
          {!volumeSupported ? (
            <Notice>Volume is controlled on the selected destination.</Notice>
          ) : null}
        </Console>
      </Overlay>
    </Dialog>
  )
}
