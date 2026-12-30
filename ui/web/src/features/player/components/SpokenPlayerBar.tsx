import { BookHeadphones, ListMusic, Pause, Play, Podcast, RotateCcw, RotateCw, SkipBack, SkipForward } from 'lucide-react'
import type { RefObject } from 'react'
import styled from 'styled-components'
import { formatVideoTime } from '@/features/catalog/utils/video-time'
import { useNotificationStore } from '@/features/notification/stores/notification-store'
import { chapterAt, kindOf, nextChapterStart } from '@/features/session/services/spoken-item'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { Spinner } from '@/shared/components/ui/spinner'
import { useImageBlob } from '@/shared/hooks/use-image-blob'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { backToMusic, SECONDS_AHEAD, SECONDS_BACK, spokenControls } from '../services/spoken-controls'
import { usePlayerStore } from '../stores/player-store'
import { useSpokenTime } from '../stores/player-time-tracker'
import { isToPlay, useSpokenStore } from '../stores/spoken-store'
import {
  CoverThumbnail,
  NarrowPlaceInItem,
  PlayButton,
  PlayerContainer,
  PlayerContent,
  TrackDisplay,
  TrackInfo,
  TrackSubtitle,
  TrackTitle,
  TransportControls,
  VolumeSliderWrap,
} from './player-bar-styles'
import { PlayerBarButton } from './PlayerBarButton'
import { SpokenProgress, SpokenStatusAnnouncer } from './SpokenProgress'
import { SpokenMoreMenu, SpokenToolButtons } from './SpokenTools'
import { VolumeControls } from './VolumeControls'

const PHONE_QUERY = '(max-width: 767px)'

const BookContent = styled(PlayerContent)`
  @media (min-width: 768px) {
    grid-template-columns: minmax(min-content, 1fr) minmax(0, 40rem) minmax(min-content, 1fr);
  }

  /* The times and the slider need the room that the cover and a long volume slider take. */
  @media (min-width: 768px) and (max-width: 959px) {
    ${CoverThumbnail} {
      display: none;
    }

    ${VolumeSliderWrap} {
      width: 2.5rem;
    }
  }
`

const BookDisplay = styled(TrackDisplay)`
  @media (min-width: 768px) {
    display: flex;
  }
`

const BookInfo = styled(TrackInfo)`
  flex: 1;
  container-type: inline-size;
`

const BookSubtitle = styled.div`
  display: flex;
  align-items: baseline;
  justify-content: center;
  gap: var(--space-md);
  min-width: 0;
`

const Cover = styled.img`
  width: 100%;
  height: 100%;
  object-fit: cover;
`

const CoverPlaceholder = styled.div`
  display: flex;
  width: 100%;
  height: 100%;
  align-items: center;
  justify-content: center;
  background-color: var(--color-secondary);
  color: var(--color-muted-foreground);
`

const SkipFace = styled.span`
  position: relative;
  display: grid;
  place-items: center;

  /* The arrow runs around the number, where the icons of other buttons stand alone. */
  &&& svg {
    width: 1.75rem;
    height: 1.75rem;
  }
`

const SkipSeconds = styled.span`
  position: absolute;
  top: calc(50% - 0.5rem);
  ${textRole('caption')}
  font-weight: 600;
  font-variant-numeric: tabular-nums;
`

function ItemCover({ item }: { item: SpokenItemResource }) {
  const { src } = useImageBlob(item.coverUrl)
  const Icon = kindOf(item) === 'episode' ? Podcast : BookHeadphones

  return src
    ? <Cover src={src} alt="" />
    : <CoverPlaceholder><Icon size={18} aria-hidden="true" /></CoverPlaceholder>
}

function SkipButton({ seconds }: { seconds: number }) {
  const { t } = useTranslation()
  const isAhead = seconds > 0
  const Arrow = isAhead ? RotateCw : RotateCcw

  return (
    <PlayerBarButton
      label={t(isAhead ? 'player.spoken.ahead' : 'player.spoken.back', { seconds: Math.abs(seconds) })}
      onClick={() => spokenControls.skip(seconds)}
    >
      <SkipFace aria-hidden="true">
        <Arrow strokeWidth={1.5} />
        <SkipSeconds>{Math.abs(seconds)}</SkipSeconds>
      </SkipFace>
    </PlayerBarButton>
  )
}

function Transport({ item, playButton }: { item: SpokenItemResource; playButton?: RefObject<HTMLButtonElement | null> }) {
  const { t } = useTranslation()
  const isPlaying = useSpokenStore(state => state.isPlaying)
  const toPlay = useSpokenStore(isToPlay)
  const isStarting = toPlay && !isPlaying
  const isLastChapter = nextChapterStart(item, useSpokenTime()) === null

  return (
    <TransportControls role="group" aria-label="Playback controls">
      <PlayerBarButton label={t('player.spoken.previousChapter')} onClick={spokenControls.previousChapter}>
        <SkipBack size={16} />
      </PlayerBarButton>
      <SkipButton seconds={-SECONDS_BACK} />
      <PlayButton
        ref={playButton}
        variant="secondary"
        size="icon"
        onClick={() => { spokenControls.setPlaying(!toPlay) }}
        aria-label={toPlay ? t('player.pause') : t('player.play')}
        aria-busy={isStarting}
      >
        {isStarting && <Spinner size={18} />}
        {isPlaying && <Pause size={18} fill="currentColor" />}
        {!toPlay && <Play size={18} fill="currentColor" />}
      </PlayButton>
      <SkipButton seconds={SECONDS_AHEAD} />
      <PlayerBarButton label={t('player.spoken.nextChapter')} disabled={isLastChapter} onClick={spokenControls.nextChapter}>
        <SkipForward size={16} />
      </PlayerBarButton>
    </TransportControls>
  )
}

function Subtitle({ item }: { item: SpokenItemResource }) {
  const { t } = useTranslation()
  const time = useSpokenTime()
  const { index, title } = chapterAt(item, time)
  const chapter = item.chapters.length > 0 ? title ?? t('player.spoken.chapter', { number: index + 1 }) : null

  return (
    <BookSubtitle>
      <TrackSubtitle>{[chapter, item.byline].filter(part => part !== null).join(' · ')}</TrackSubtitle>
      {chapter !== null && (
        <NarrowPlaceInItem title={t('player.spoken.wholeTime')}>{formatVideoTime(time)}</NarrowPlaceInItem>
      )}
    </BookSubtitle>
  )
}

/** The player bar for a book or an episode. The queue of songs waits meanwhile, and one button leads back to it. */
export function SpokenPlayerBar({ item, playButton }: { item: SpokenItemResource; playButton?: RefObject<HTMLButtonElement | null> }) {
  const { t } = useTranslation()
  const isPhone = useMediaQuery(PHONE_QUERY)
  const hasMusic = usePlayerStore(state => state.currentTrack !== null)
  // One surface holds the well at a time: the open notification pane takes it from the display.
  const paneHoldsWell = useNotificationStore(state => state.isPopoutOpen)

  return (
    <PlayerContainer aria-label="Playback">
      <SpokenStatusAnnouncer />
      <BookContent>
        <Transport item={item} playButton={playButton} />
        <BookDisplay
          role="group"
          aria-label={t('player.nowPlaying')}
          data-well={paneHoldsWell ? 'yielded' : 'held'}
        >
          <CoverThumbnail><ItemCover item={item} /></CoverThumbnail>
          <BookInfo>
            <TrackTitle textRole="body-sm" text={item.title} title={item.title} />
            <Subtitle item={item} />
            <SpokenProgress item={item} />
          </BookInfo>
          {hasMusic && !isPhone && (
            <PlayerBarButton label={t('player.spoken.backToMusic')} onClick={() => { backToMusic() }}>
              <ListMusic size={16} />
            </PlayerBarButton>
          )}
        </BookDisplay>
        <VolumeControls before={isPhone ? null : <SpokenToolButtons />}>
          {isPhone && <SpokenMoreMenu />}
        </VolumeControls>
      </BookContent>
    </PlayerContainer>
  )
}
