import type { ReactNode } from 'react'
import { Button } from '@/shared/components/ui/button'
import { DropdownMenuItem } from '@/shared/components/ui/dropdown-menu'
import { Slider } from '@/shared/components/ui/slider'
import styled from 'styled-components'
import { useNavigate } from 'react-router-dom'
import { Play, Pause, SkipBack, SkipForward, SlidersHorizontal, Volume2, VolumeX } from 'lucide-react'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { getCurrentTime } from '@/features/player/stores/player-time-tracker'
import { usePlayerVolume } from '@/features/player/hooks/use-player-volume'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import { useNotificationStore } from '@/features/notification/stores/notification-store'
import { RadioPlayerBar } from '@/features/radio/components/RadioPlayerBar'
import { ProgressBar } from './ProgressBar'
import { PlaybackRecoveryAnnouncer } from './PlaybackRecoveryStatus'
import { RepeatButton, ShuffleButton } from './QueueModeButtons'
import { TrackCredits } from './TrackCredits'
import { textRole, wellColors, wellHandoffTransition, wellShading, wellYielded } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { CoverArt } from '@/shared/components/cover-art'
import { PlaybackDestinationSelector } from '@/features/session/components/PlaybackDestinationSelector'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { useParty } from '@/features/party/hooks/use-party'
import { partyPlaybackActions, usePartyPlayback } from '@/features/party/hooks/use-party-playback'
import type { PartyPlaybackMode } from '@/features/party/stores/party-playback-store'
import { PartyChip } from '@/features/party/components/PartyChip'
import { PartyEntryPrompts } from '@/features/party/components/PartyEntryPrompts'
import { PartyInviteButton } from '@/features/party/components/PartyInviteButton'
import type { PartyPlayback } from '@/features/party/services/party-entry'

export function NowPlayingBar() {
  const activeRadioStation = useRadioStore((s) => s.activeStation)
  const { mode } = usePartyPlayback()

  return (
    <>
      <PartyStartPrompt />
      <PartyEntryPrompts />
      {mode !== 'idle'
        ? <PartyPlayerBar mode={mode} />
        : activeRadioStation
          ? <RadioPlayerBar />
          : <MusicPlayerBar />}
    </>
  )
}

const PlayerContainer = styled.section`
  border-top: 1px solid var(--color-border);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
`

const PlayerContent = styled.div`
  display: grid;
  grid-template-columns: minmax(12.5rem, 1fr) minmax(0, 40rem) minmax(12.5rem, 1fr);
  align-items: center;
  gap: var(--space-lg);
  max-width: 76rem;
  margin: 0 auto;
  padding: 6px var(--space-lg) 8px;

  @media (max-width: 1023px) {
    grid-template-columns: minmax(11.5rem, 1fr) minmax(0, 40rem) minmax(11.5rem, 1fr);
    gap: var(--space-md);
  }

  @media (max-width: 767px) {
    grid-template-columns: auto minmax(0, 1fr);
    gap: var(--space-sm);
    padding: 6px var(--space-md) 8px;
  }

  /* The controls do not fit side by side. */
  @media (max-width: 359px) {
    grid-template-columns: minmax(0, 1fr);
    justify-items: center;
  }
`

const TrackDisplay = styled.div`
  ${wellColors('var(--color-muted)')}

  display: grid;
  grid-template-columns: 3rem minmax(0, 1fr);
  align-items: center;
  gap: var(--space-md);
  min-width: 0;
  padding: var(--space-sm) var(--space-md);
  border-radius: var(--radius-lg);
  background-color: var(--color-muted);
  ${wellShading}
  ${wellHandoffTransition}
  color: var(--color-foreground);

  &[data-well='yielded'] {
    ${wellYielded}
  }

  [data-slot='slider-track'] {
    background-color: color-mix(in srgb, var(--color-input-boundary) 90%, var(--color-foreground));
  }

  @media (max-width: 767px) {
    grid-column: 1 / -1;
    grid-row: 1;
    justify-self: stretch;
  }
`

const CoverThumbnail = styled.div`
  width: 3rem;
  height: 3rem;
  overflow: hidden;
  border-radius: var(--radius-md);
`

const TrackInfo = styled.div`
  min-width: 0;
  text-align: center;
`

const TrackTitle = styled(ContentText)`
  display: block;
  margin: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  font-weight: 500;
`

const TrackSubtitle = styled.p`
  margin: 0;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
  ${textRole('caption')}
  color: var(--well-secondary-text);
`

const TransportControls = styled.div`
  display: flex;
  align-items: center;
  justify-self: end;
  gap: var(--space-sm);

  @media (max-width: 1023px) {
    gap: var(--space-xs);
  }

  @media (max-width: 767px) {
    justify-self: start;
  }

  @media (max-width: 359px) {
    justify-self: center;
  }
`

const PlayButton = styled(Button)`
  width: 2.5rem;
  height: 2.5rem;
`

const VolumeGroup = styled.div`
  display: flex;
  align-items: center;
  justify-self: start;
  gap: var(--space-sm);

  @media (max-width: 1023px) {
    gap: var(--space-xs);
  }

  @media (max-width: 767px) {
    justify-self: stretch;
    justify-content: flex-end;
    min-width: 0;
  }

  @media (max-width: 359px) {
    justify-self: center;
  }
`

const VolumeSliderWrap = styled.div`
  display: flex;
  width: 5rem;
  min-width: 2rem;
  align-items: center;
`

/** A button the bar has room for only in a wide window. */
const WideBarButton = styled(Button)`
  @media (max-width: 1199px) {
    display: none;
  }
`

function MusicPlayerBar() {
  const currentTrack = usePlayerStore((s) => s.currentTrack)
  const isPlaying = usePlayerStore((s) => s.isPlaying)
  const setIsPlaying = usePlayerStore((s) => s.setIsPlaying)
  const playNext = usePlayerStore((s) => s.playNext)
  const playPrevious = usePlayerStore((s) => s.playPrevious)
  // One surface holds the well at a time: the open notification pane takes it from the display.
  const paneHoldsWell = useNotificationStore((s) => s.isPopoutOpen)

  if (!currentTrack) return null

  return (
    <PlayerContainer aria-label="Playback">
      <PlaybackRecoveryAnnouncer />
      <PlayerContent>
        <TransportControls role="group" aria-label="Playback controls">
          <ShuffleButton />
          <Button variant="ghost" size="icon" onClick={playPrevious} aria-label="Previous">
            <SkipBack size={16} />
          </Button>
          <PlayButton
            variant="secondary"
            size="icon"
            onClick={() => setIsPlaying(!isPlaying)}
            aria-label={isPlaying ? 'Pause' : 'Play'}
          >
            {isPlaying ? <Pause size={18} fill="currentColor" /> : <Play size={18} fill="currentColor" />}
          </PlayButton>
          <Button variant="ghost" size="icon" onClick={playNext} aria-label="Next">
            <SkipForward size={16} />
          </Button>
          <RepeatButton />
        </TransportControls>

        <TrackDisplay role="group" aria-label="Now playing" data-well={paneHoldsWell ? 'yielded' : 'held'}>
          <CoverThumbnail>
            <CoverArt albumPublicId={currentTrack.albumPublicId} iconSize={18} />
          </CoverThumbnail>
          <TrackInfo>
            <TrackTitle
              textRole="body-sm"
              text={currentTrack.title}
              language={currentTrack.albumLanguage}
              title={currentTrack.title}
            />
            <TrackSubtitle>
              <TrackCredits track={currentTrack} textRole="caption" />
            </TrackSubtitle>
            <ProgressBar />
          </TrackInfo>
        </TrackDisplay>

        <VolumeSlider>
          <PartyInviteButton kind="jam" playback={musicPlayback} />
        </VolumeSlider>
      </PlayerContent>
    </PlayerContainer>
  )
}

/** The most songs a party starts with after the current one. */
const PARTY_QUEUE_LIMIT = 500

/** The user's music as a jam starts from it: the current song at its position, then the songs queued after it. */
function musicPlayback(): PartyPlayback | null {
  const { queue, currentIndex, currentTrack } = usePlayerStore.getState()
  if (currentTrack === null) {
    return null
  }
  return {
    current: {
      type: 'song',
      id: currentTrack.publicId,
    },
    position: getCurrentTime(),
    queue: queue
      .slice(currentIndex + 1, currentIndex + 1 + PARTY_QUEUE_LIMIT)
      .map((track) => ({
        type: 'song' as const,
        id: track.publicId,
      })),
  }
}

function EqualizerButton() {
  const navigate = useNavigate()

  return (
    <WideBarButton variant="ghost" size="icon" onClick={() => { navigate('/equalizer') }} aria-label="Equalizer">
      <SlidersHorizontal size={16} />
    </WideBarButton>
  )
}

function EqualizerEntry() {
  const navigate = useNavigate()

  return (
    <DropdownMenuItem onSelect={() => { navigate('/equalizer') }}>
      Equalizer
    </DropdownMenuItem>
  )
}

function VolumeSlider({ children }: { children?: ReactNode }) {
  const { silent, toggleMute, slider } = usePlayerVolume()

  return (
    <VolumeGroup>
      <Button
        variant="ghost"
        size="icon"
        onClick={toggleMute}
        aria-label={silent ? 'Unmute' : 'Mute'}
      >
        {silent ? <VolumeX size={16} /> : <Volume2 size={16} />}
      </Button>
      <VolumeSliderWrap>
        <Slider {...slider} aria-label="Volume" />
      </VolumeSliderWrap>
      <EqualizerButton />
      <PlaybackDestinationSelector compact>
        <EqualizerEntry />
      </PlaybackDestinationSelector>
      {children}
    </VolumeGroup>
  )
}

const PartyStatus = styled.div`
  display: flex;
  align-items: center;
  justify-content: center;
  gap: var(--space-sm);
  min-width: 0;
  ${textRole('caption')}
  color: var(--well-secondary-text);
`

const PARTY_STATUS: Record<Exclude<PartyPlaybackMode, 'idle'>, string> = {
  following: 'Playing with the party',
  'stepped-out': 'Stepped out of the party',
  elsewhere: 'Playing on another device',
  standby: 'Not playing on any of your devices',
}

/**
 * The player bar while the account takes part in a party. In the tab that plays the party it
 * shows the party's item, and its transport steers the party or, without control, steps out; in
 * another tab it offers to play the party here.
 */
function PartyPlayerBar({ mode }: { mode: Exclude<PartyPlaybackMode, 'idle'> }) {
  const { party } = useParty()
  const { needsGesture } = usePartyPlayback()
  const isPlaying = usePlayerStore((s) => s.isPlaying)
  const setIsPlaying = usePlayerStore((s) => s.setIsPlaying)
  const playNext = usePlayerStore((s) => s.playNext)
  const playPrevious = usePlayerStore((s) => s.playPrevious)
  const paneHoldsWell = useNotificationStore((s) => s.isPopoutOpen)
  const plays = mode === 'following' || mode === 'stepped-out'
  const item = party?.currentItem ?? null
  const queued = party?.queue?.find((entry) => entry.publicId === item?.publicId) ?? null
  const jam = party?.kind === 'jam'
  const title = queued?.title ?? (party === null ? 'Party' : jam ? 'Jam' : 'Watch party')

  return (
    <PlayerContainer aria-label="Party playback">
      <PlayerContent>
        <TransportControls role="group" aria-label="Playback controls">
          {plays && jam && (
            <Button variant="ghost" size="icon" onClick={playPrevious} aria-label="Previous">
              <SkipBack size={16} />
            </Button>
          )}
          {plays && (
            <PlayButton
              variant="secondary"
              size="icon"
              onClick={() => setIsPlaying(!isPlaying)}
              aria-label={isPlaying ? 'Pause' : 'Play'}
            >
              {isPlaying ? <Pause size={18} fill="currentColor" /> : <Play size={18} fill="currentColor" />}
            </PlayButton>
          )}
          {plays && jam && (
            <Button variant="ghost" size="icon" onClick={playNext} aria-label="Next">
              <SkipForward size={16} />
            </Button>
          )}
        </TransportControls>

        <TrackDisplay role="group" aria-label="Now playing" data-well={paneHoldsWell ? 'yielded' : 'held'}>
          <CoverThumbnail>
            <CoverArt iconSize={18} />
          </CoverThumbnail>
          <TrackInfo>
            <TrackTitle textRole="body-sm" text={title} title={title} />
            {queued?.subtitle && (
              <TrackSubtitle>{queued.subtitle}</TrackSubtitle>
            )}
            <PartyStatus role="status">
              <span>{PARTY_STATUS[mode]}</span>
              {mode === 'stepped-out' && (
                <Button variant="link" size="sm" onClick={partyPlaybackActions.backToParty}>
                  Back to the party
                </Button>
              )}
              {(mode === 'elsewhere' || mode === 'standby') && (
                <Button variant="link" size="sm" onClick={partyPlaybackActions.playHere}>
                  Play here
                </Button>
              )}
              {plays && needsGesture && (
                <Button variant="link" size="sm" onClick={partyPlaybackActions.resumeFromGesture}>
                  Tap to play
                </Button>
              )}
            </PartyStatus>
            {plays && jam && <ProgressBar />}
          </TrackInfo>
        </TrackDisplay>

        <VolumeSlider>
          <PartyChip kind="jam" />
        </VolumeSlider>
      </PlayerContent>
    </PlayerContainer>
  )
}

/**
 * Asks before personal playback starts while the account takes part in a party: leaving the
 * party plays it, and a song in a jam or a video in a watch party can join the party's queue.
 */
function PartyStartPrompt() {
  const { pendingStart } = usePartyPlayback()

  return (
    <Dialog
      open={pendingStart !== null}
      onOpenChange={(open) => {
        if (!open) partyPlaybackActions.resolvePendingStart('cancel')
      }}
    >
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Leave the party to play this?</DialogTitle>
          <DialogDescription>
            {pendingStart?.addable
              ? 'You can leave the party and play it on your own, or add it to the party instead.'
              : 'Playing it on your own means leaving the party.'}
          </DialogDescription>
        </DialogHeader>
        <DialogFooter>
          <Button variant="ghost" onClick={() => partyPlaybackActions.resolvePendingStart('cancel')}>
            Cancel
          </Button>
          {pendingStart?.addable && (
            <Button variant="secondary" onClick={() => partyPlaybackActions.resolvePendingStart('add')}>
              Add to party
            </Button>
          )}
          <Button onClick={() => partyPlaybackActions.resolvePendingStart('leave')}>
            Leave and play
          </Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
