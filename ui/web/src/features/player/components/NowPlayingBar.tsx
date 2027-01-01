import { Button } from '@/shared/components/ui/button'
import { useRef, type RefObject } from 'react'
import styled from 'styled-components'
import { Play, Pause, SkipBack, SkipForward } from 'lucide-react'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { getCurrentTime } from '@/features/player/stores/player-time-tracker'
import { useRadioStore } from '@/features/radio/stores/radio-store'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { useNotificationStore } from '@/features/notification/stores/notification-store'
import { RadioPlayerBar } from '@/features/radio/components/RadioPlayerBar'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import { EpisodeWait, EpisodeWaitAnnouncer } from './EpisodeWait'
import { ProgressBar } from './ProgressBar'
import { PlaybackRecoveryAnnouncer } from './PlaybackRecoveryStatus'
import { RepeatButton, ShuffleButton } from './QueueModeButtons'
import { SpokenPlayerBar } from './SpokenPlayerBar'
import { SpokenStatusAnnouncer } from './SpokenProgress'
import { TrackCredits } from './TrackCredits'
import { VolumeControls } from './VolumeControls'
import { textRole } from '@/shared/theme'
import { CoverArt } from '@/shared/components/cover-art'
import {
  CoverThumbnail,
  PlayButton,
  PlayerContainer,
  PlayerContent,
  TrackDisplay,
  TrackInfo,
  TrackSubtitle,
  TrackTitle,
  TransportControls,
} from './player-bar-styles'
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
import { UnansweredDevice } from '@/features/session/components/UnansweredDevice'
import { useVideoPresentation } from '@/features/catalog/stores/video-presentation-store'

export function NowPlayingBar() {
  const activeRadioStation = useRadioStore((s) => s.activeStation)
  const spokenItem = useSpokenStore((s) => s.item)
  const { mode } = usePartyPlayback()
  // The film player covers this bar and says itself that a device does not answer.
  const isFilmOpen = useVideoPresentation((s) => s.presented !== null)
  const isRoomTaken = useContextPanelStore((s) => s.yieldsRoom)
  const playButton = useRef<HTMLButtonElement>(null)

  return (
    <>
      <PartyStartPrompt />
      <PartyEntryPrompts />
      {mode === 'idle' && !activeRadioStation && !isFilmOpen && <UnansweredDevice playButton={playButton} />}
      {isRoomTaken ? <EpisodeWaitAnnouncer /> : <EpisodeWait playButton={playButton} />}
      {isRoomTaken
        // The bar is away, and what it says of the playback is still heard.
        ? spokenItem ? <SpokenStatusAnnouncer /> : <PlaybackRecoveryAnnouncer />
        : mode !== 'idle'
          ? <PartyPlayerBar mode={mode} />
          : activeRadioStation
            ? <RadioPlayerBar />
            : spokenItem
              ? <SpokenPlayerBar item={spokenItem} playButton={playButton} />
              : <MusicPlayerBar playButton={playButton} />}
    </>
  )
}

function MusicPlayerBar({ playButton }: { playButton: RefObject<HTMLButtonElement | null> }) {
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
            ref={playButton}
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

        <VolumeControls>
          <PartyInviteButton kind="jam" playback={musicPlayback} />
        </VolumeControls>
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

        <VolumeControls>
          <PartyChip kind="jam" />
        </VolumeControls>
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
