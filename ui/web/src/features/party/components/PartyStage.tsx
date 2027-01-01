import { useEffect, useState } from 'react'
import styled, { css } from 'styled-components'
import { Dialog as DialogPrimitive } from 'radix-ui'
import {
  Maximize,
  Minimize,
  Pause,
  Play,
  RotateCcw,
  RotateCw,
  Settings2,
  Volume2,
  VolumeX,
  X,
} from 'lucide-react'
import { CinemaButton } from '@/features/catalog/components/CinemaControls'
import { CinemaSettings } from '@/features/catalog/components/CinemaSettings'
import { CinemaTimeline } from '@/features/catalog/components/CinemaTimeline'
import { useVideoPlaybackInformation } from '@/features/catalog/hooks/use-video-playback-information'
import { useVideoPresentation } from '@/features/catalog/stores/video-presentation-store'
import { formatVideoTime } from '@/features/catalog/utils/video-time'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { requestPlayback, type PlaybackIntent } from '@/features/session/services/playback-execution'
import { Button } from '@/shared/components/ui/button'
import { Dialog } from '@/shared/components/ui/dialog'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { Slider } from '@/shared/components/ui/slider'
import { useTranslation } from '@/shared/i18n'
import { createLogger } from '@/shared/lib/logger'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useParty } from '../hooks/use-party'
import { partyPlaybackActions, usePartyPlayback } from '../hooks/use-party-playback'
import { useNarrowLayout, usePartyViewOpen } from '../hooks/use-party-view'
import { usePartyVideoClaim, usePartyVideoPresented } from '../hooks/use-party-video'
import { currentQueueItem } from '../party-state'
import { closePartyView, isNarrowLayout } from '../services/party-view'
import { usePartyPlaybackStore } from '../stores/party-playback-store'
import { usePartyViewStore } from '../stores/party-view-store'
import { PartyChip } from './PartyChip'
import { PartyPanel } from './PartyPanel'
import { ErrorText, Muted } from './party-styles'

const SKIP_SECONDS = 10

const logger = createLogger('PartyStage')

const StageColumn = styled.div<{ $fullScreen: boolean }>`
  display: flex;
  flex: 1;
  flex-direction: column;
  gap: var(--space-md);
  min-width: 0;
  min-height: 0;
  ${({ $fullScreen }) => $fullScreen && css`
    gap: 0;
    background: var(--color-card);
  `}
`

const InlineStage = styled.section`
  display: flex;
  height: 100%;
  min-height: 0;
  padding: var(--space-lg);
`

const FullScreenStage = styled(DialogPrimitive.Content)`
  position: fixed;
  inset: 0;
  z-index: 50;
  display: flex;
  background: var(--color-card);
  color: var(--color-foreground);
  outline: none;
`

const Header = styled.header<{ $fullScreen: boolean }>`
  display: flex;
  align-items: center;
  gap: var(--space-md);
  min-width: 0;
  ${({ $fullScreen }) => $fullScreen && css`
    padding: var(--space-sm) var(--space-md);
    border-bottom: 1px solid var(--color-border);
  `}
`

const Titles = styled.div`
  display: flex;
  flex: 1;
  flex-direction: column;
  min-width: 0;
`

const Title = styled(ContentText)`
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-foreground);
`

const Subtitle = styled(ContentText)`
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-muted-foreground);
`

/** The picture's frame. Below the context panel's width it keeps the video's own shape at the top, above the sheet's peek. */
const Screen = styled.div<{ $fullScreen: boolean }>`
  position: relative;
  display: flex;
  flex: 1;
  align-items: center;
  justify-content: center;
  min-height: 0;
  overflow: hidden;
  background: black;
  ${({ $fullScreen }) => !$fullScreen && css`
    border-radius: var(--radius-lg);

    @media (max-width: 1023px) {
      flex: none;
      aspect-ratio: 16 / 9;
    }
  `}
`

const VideoBox = styled.div`
  position: absolute;
  inset: 0;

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
`

const ScreenSkeleton = styled(Skeleton)`
  position: absolute;
  inset: 0;
`

const Notice = styled.div`
  position: relative;
  z-index: 1;
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: var(--space-sm);
  max-width: 28rem;
  margin: var(--space-md);
  padding: var(--space-md);
  border-radius: var(--radius-lg);
  background: var(--color-card);
  color: var(--color-card-foreground);
  text-align: center;

  p {
    margin: 0;
    ${textRole('body')}
  }
`

const Console = styled.footer<{ $fullScreen: boolean }>`
  position: relative;
  display: flex;
  flex-direction: column;
  gap: var(--space-sm);
  ${({ $fullScreen }) => $fullScreen && css`
    padding: var(--space-sm) var(--space-md);
    border-top: 1px solid var(--color-border);
  `}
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
  min-width: 0;
  color: var(--color-muted-foreground);
`

const Chapter = styled.span`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('caption')}
`

const Time = styled.span`
  flex-shrink: 0;
  ${textRole('timecode')}
`

const VolumeWrap = styled.div`
  display: flex;
  width: 5rem;
  align-items: center;
`

const StatusLine = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: center;
  gap: var(--space-sm);
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const SettingsPanel = styled.section`
  position: absolute;
  right: 0;
  bottom: 100%;
  z-index: 2;
  width: min(26rem, calc(100vw - 2rem));
  max-height: calc(100dvh - 15rem);
  overflow-y: auto;
  padding: var(--space-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-xl);
  background: var(--color-popover);
  color: var(--color-popover-foreground);
  box-shadow: 0 4px 24px rgba(0, 0, 0, 0.4);

  p {
    ${textRole('body')}
  }
`

const SettingsHeader = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-sm);

  h2 {
    margin: 0;
    ${textRole('subtitle')}
  }
`

/** The party over the full-screen video, where the context panel is out of sight. It stays flat. */
const PanelOverVideo = styled.aside`
  display: flex;
  flex-direction: column;
  gap: var(--space-sm);
  width: min(360px, 100%);
  flex-shrink: 0;
  position: relative;
  overflow-y: auto;
  padding: var(--space-md);
  border-left: 1px solid var(--color-border);
  background: var(--color-sidebar);
`

const PanelHeader = styled.div`
  display: flex;
  justify-content: flex-end;
`

const submit = (intent: PlaybackIntent) => {
  requestPlayback(intent).catch(useVideoPresentation.getState().reportError)
}

/**
 * The member's closing of the video lasts as long as their step out: going back to the party,
 * from here or from anywhere else, shows the video again.
 */
function useClosedWhileSteppedOut(): [boolean, () => void] {
  const [closed, setClosed] = useState(false)

  useEffect(() => usePartyPlaybackStore.subscribe(state => {
    if (state.mode !== 'stepped-out') {
      setClosed(false)
    }
  }), [])

  return [closed, () => setClosed(true)]
}

interface StageFullScreen {
  fullScreen: boolean
  /** The browser refused its full screen, so the stage covers the window only. */
  refused: boolean
  enter: () => void
  exit: () => void
}

/**
 * Full screen through the whole page, so the party panel, its dialogs and the toasts stay in
 * reach over the video. Leaving the browser's full screen leaves the stage's as well. A refusal
 * stays with the stage: the presentation's error slot would abandon the video's pending wait.
 */
function useStageFullScreen(): StageFullScreen {
  const [fullScreen, setFullScreen] = useState(false)
  const [refused, setRefused] = useState(false)

  useEffect(() => {
    if (!fullScreen) {
      return undefined
    }
    const left = () => {
      if (document.fullscreenElement === null) {
        setFullScreen(false)
      }
    }
    document.addEventListener('fullscreenchange', left)
    return () => {
      document.removeEventListener('fullscreenchange', left)
      if (document.fullscreenElement) {
        document.exitFullscreen().catch((error: unknown) => {
          logger.warn('The browser did not leave full screen with the party stage.', error)
        })
      }
    }
  }, [fullScreen])

  const enter = () => {
    setFullScreen(true)
    setRefused(false)
    // A sheet opened before would stay under the full-screen stage; the chip opens it again above.
    if (isNarrowLayout()) {
      usePartyViewStore.getState().closeSheet()
    }
    if (typeof document.documentElement.requestFullscreen !== 'function') {
      setRefused(true)
      return
    }
    document.documentElement.requestFullscreen().catch((error: unknown) => {
      logger.info('The browser refused full screen for the party stage.', error)
      setRefused(true)
    })
  }

  return { fullScreen, refused, enter, exit: () => setFullScreen(false) }
}

function VolumeControl() {
  const { t } = useTranslation()
  const stored = usePlayerStore(state => (state.muted ? 0 : state.volume / 100))
  const [draft, setDraft] = useState<number | null>(null)
  const [lastAudible, setLastAudible] = useState(1)
  const volume = Math.max(0, Math.min(1, draft ?? stored))

  const toggleMute = () => {
    if (volume > 0) {
      setLastAudible(volume)
      submit({ action: 'volume', volume: 0 })
      return
    }
    submit({ action: 'volume', volume: lastAudible })
  }

  return (
    <>
      <CinemaButton label={volume > 0 ? t('party.stage.mute') : t('party.stage.unmute')} onClick={toggleMute}>
        {volume > 0 ? <Volume2 size={20} /> : <VolumeX size={20} />}
      </CinemaButton>
      <VolumeWrap>
        <Slider
          aria-label={t('party.stage.volume')}
          aria-valuetext={`${Math.round(volume * 100)}%`}
          min={0}
          max={1}
          step={0.01}
          value={[volume]}
          onValueChange={([value]) => setDraft(value)}
          onValueCommit={([value]) => {
            setDraft(null)
            submit({ action: 'volume', volume: value })
          }}
        />
      </VolumeWrap>
    </>
  )
}

interface StageConsoleProps {
  partyId: string
  videoId: string
  title: string
  fullScreen: boolean
  onFullScreen: () => void
}

/** The video's controls: they steer the party with control, and step the member out without it. */
function StageConsole({ partyId, videoId, title, fullScreen, onFullScreen }: StageConsoleProps) {
  const { t } = useTranslation()
  const [settingsOpen, setSettingsOpen] = useState(false)
  const information = useVideoPlaybackInformation(videoId, partyId)
  const currentTime = useVideoPresentation(state => state.currentTime)
  const pendingSeek = useVideoPresentation(state => state.pendingSeekPosition)
  const reportedDuration = useVideoPresentation(state => state.duration)
  const buffered = useVideoPresentation(state => state.bufferedUntil)
  const playing = useVideoPresentation(state => state.state === 'playing')
  const partyDuration = useParty().party?.currentItem?.duration ?? 0
  const duration = reportedDuration > 0 ? reportedDuration : partyDuration
  const time = pendingSeek ?? currentTime
  const chapter = information.data?.chapters.find(item => time >= item.start && time < item.end)
  const seekTo = (position: number) => submit({ action: 'seek', position: Math.max(0, Math.min(duration, position)) })

  return (
    <Console $fullScreen={fullScreen}>
      {settingsOpen && (
        <SettingsPanel aria-label={t('party.stage.settings')} data-cinema-panel>
          <SettingsHeader>
            <h2>{t('party.stage.settings')}</h2>
            <CinemaButton label={t('party.stage.closeSettings')} onClick={() => setSettingsOpen(false)}>
              <X size={18} />
            </CinemaButton>
          </SettingsHeader>
          <CinemaSettings information={information.data} local />
        </SettingsPanel>
      )}
      <Readout>
        <Chapter>{chapter?.title ?? title}</Chapter>
        <Time>
          {formatVideoTime(time)} / {formatVideoTime(duration)}
        </Time>
      </Readout>
      <CinemaTimeline
        videoId={videoId}
        time={time}
        duration={duration}
        buffered={buffered ?? 0}
        disabled={false}
        information={information.data}
        previewUrl={information.previewUrl}
        onSeek={seekTo}
      />
      <Row>
        <CinemaButton label={t('party.stage.back')} onClick={() => seekTo(time - SKIP_SECONDS)}>
          <RotateCcw size={20} />
        </CinemaButton>
        <CinemaButton
          label={playing ? t('party.stage.pause') : t('party.stage.play')}
          onClick={() => submit({ action: playing ? 'pause' : 'play' })}
        >
          {playing ? <Pause size={22} /> : <Play size={22} />}
        </CinemaButton>
        <CinemaButton label={t('party.stage.forward')} onClick={() => seekTo(time + SKIP_SECONDS)}>
          <RotateCw size={20} />
        </CinemaButton>
        <VolumeControl />
        <PartyChip kind="watch_party" />
        <CinemaButton
          label={t('party.stage.settings')}
          aria-expanded={settingsOpen}
          onClick={() => setSettingsOpen(open => !open)}
        >
          <Settings2 size={20} />
        </CinemaButton>
        <CinemaButton
          label={fullScreen ? t('party.stage.exitFullScreen') : t('party.stage.fullScreen')}
          onClick={onFullScreen}
        >
          {fullScreen ? <Minimize size={20} /> : <Maximize size={20} />}
        </CinemaButton>
      </Row>
    </Console>
  )
}

interface StageBodyProps {
  partyId: string
  fullScreen: boolean
  /** The browser refused its full screen, so the full-screen stage covers the window only. */
  fullScreenRefused?: boolean
  onFullScreen: () => void
}

/** The stage's title, picture and controls, inline in the main area or over the whole screen. */
function StageBody({ partyId, fullScreen, fullScreenRefused = false, onFullScreen }: StageBodyProps) {
  const { t } = useTranslation()
  const { party } = useParty()
  const { mode, needsGesture } = usePartyPlayback()
  const presented = usePartyVideoPresented(partyId)
  const error = useVideoPresentation(state => state.error)
  const [closed, close] = useClosedWhileSteppedOut()
  const [container, setContainer] = useState<HTMLDivElement | null>(null)
  usePartyVideoClaim('stage', container)

  const item = party === null ? null : currentQueueItem(party)
  const title = item?.title ?? t('party.kind.watch_party')
  const videoId = party?.videoId ?? null
  const plays = mode === 'following' || mode === 'stepped-out'
  const hiddenByClose = closed && mode === 'stepped-out'
  const videoShown = plays && presented && videoId !== null && !hiddenByClose
  const heading = <Title element="h1" textRole="title" text={title} title={title} />

  const closeVideo = () => {
    close()
    partyPlaybackActions.stepOut()
  }

  return (
    <StageColumn $fullScreen={fullScreen}>
      <Header $fullScreen={fullScreen}>
        <Titles>
          {fullScreen ? <DialogPrimitive.Title asChild>{heading}</DialogPrimitive.Title> : heading}
          {item?.subtitle && <Subtitle element="p" textRole="body-sm" text={item.subtitle} />}
        </Titles>
        {videoShown && (
          <CinemaButton label={t('party.stage.close')} onClick={closeVideo}>
            <X size={20} />
          </CinemaButton>
        )}
      </Header>

      <Screen $fullScreen={fullScreen}>
        <VideoBox ref={setContainer} data-testid="party-stage-video" hidden={!videoShown} />
        {party === null && <ScreenSkeleton aria-busy="true" aria-label={t('party.loading')} role="status" />}
        {party !== null && videoId === null && (
          <Notice>
            <p>{t('party.stage.nothingPlaying')}</p>
          </Notice>
        )}
        {party !== null && videoId !== null && (mode === 'standby' || mode === 'elsewhere') && (
          <Notice>
            <p>{mode === 'standby' ? t('party.stage.standby') : t('party.stage.elsewhere')}</p>
            <Button onClick={partyPlaybackActions.playHere}>{t('party.stage.playHere')}</Button>
          </Notice>
        )}
        {videoId !== null && plays && !presented && !hiddenByClose && (
          <ScreenSkeleton aria-busy="true" aria-label={t('common.loading')} role="status" />
        )}
        {hiddenByClose && (
          <Notice role="status">
            <p>{t('party.stage.steppedOut')}</p>
            <Button onClick={partyPlaybackActions.backToParty}>{t('party.stage.backToParty')}</Button>
          </Notice>
        )}
        {videoShown && needsGesture && (
          <Notice>
            <p>{t('party.stage.needsGesture')}</p>
            <Button onClick={partyPlaybackActions.resumeFromGesture}>{t('party.stage.tapToPlay')}</Button>
          </Notice>
        )}
      </Screen>

      {fullScreenRefused && <StatusLine role="status">{t('party.stage.fullScreenFailed')}</StatusLine>}
      {videoShown && mode === 'stepped-out' && (
        <StatusLine role="status">
          <span>{t('party.stage.steppedOut')}</span>
          <Button variant="link" size="sm" onClick={partyPlaybackActions.backToParty}>
            {t('party.stage.backToParty')}
          </Button>
        </StatusLine>
      )}
      {videoShown && (
        <StageConsole
          partyId={partyId}
          videoId={videoId}
          title={title}
          fullScreen={fullScreen}
          onFullScreen={onFullScreen}
        />
      )}
      {error !== null && <ErrorText role="alert">{error}</ErrorText>}
    </StageColumn>
  )
}

/** The party over the full-screen video while the member has it open, above the context panel's width. */
function PartyOverVideo() {
  const { t } = useTranslation()
  const open = usePartyViewOpen()
  const narrow = useNarrowLayout()
  if (!open || narrow) {
    return null
  }

  return (
    <PanelOverVideo aria-label={t('party.tab')}>
      <PanelHeader>
        <CinemaButton label={t('party.stage.closePanel')} onClick={closePartyView}>
          <X size={18} />
        </CinemaButton>
      </PanelHeader>
      <PartyPanel />
    </PanelOverVideo>
  )
}

interface PartyStageProps {
  /** The watch party the member follows. */
  publicId: string
}

/**
 * A watch party's video in the main area, beside the party in the context panel. It presents the
 * player's one host, as the picture in the party panel does while the member browses, so moving
 * between them never reloads the video. Full screen covers the page, with the party chip on the
 * video's controls; closing the video steps the member out instead of leaving the party.
 */
export function PartyStage({ publicId }: PartyStageProps) {
  const { t } = useTranslation()
  const { sessionId } = useParty()
  const { fullScreen, refused, enter, exit } = useStageFullScreen()

  if (sessionId !== publicId) {
    return (
      <InlineStage aria-label={t('party.stage.label')}>
        <Muted>{t('party.noParty')}</Muted>
      </InlineStage>
    )
  }

  if (!fullScreen) {
    return (
      <InlineStage aria-label={t('party.stage.label')}>
        <StageBody partyId={publicId} fullScreen={false} onFullScreen={enter} />
      </InlineStage>
    )
  }

  return (
    <Dialog open onOpenChange={next => { if (!next) exit() }}>
      <DialogPrimitive.Portal>
        <FullScreenStage
          aria-describedby={undefined}
          onEscapeKeyDown={event => {
            event.preventDefault()
            exit()
          }}
          onPointerDownOutside={event => event.preventDefault()}
          onInteractOutside={event => event.preventDefault()}
        >
          <StageBody partyId={publicId} fullScreen fullScreenRefused={refused} onFullScreen={exit} />
          <PartyOverVideo />
        </FullScreenStage>
      </DialogPrimitive.Portal>
    </Dialog>
  )
}
