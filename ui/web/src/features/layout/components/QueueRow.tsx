import styled from 'styled-components'
import { memo } from 'react'
import { X } from 'lucide-react'
import type { Track } from '@/features/player/stores/player-store'
import { PlayingMark } from '@/shared/components/playing-mark'
import { Button } from '@/shared/components/ui/button'
import { formatDuration } from '@/shared/utils/format-duration'
import { focusVisibleRing, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const Row = styled.div`
  display: flex;
  min-width: 0;
  width: 100%;
  min-height: 3rem;
  align-items: center;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  padding: 0.25rem;
  ${textRole('body-sm')}
  transition: background-color 60ms ease-out;

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent);
  }
`

/** As wide as the longest number in the queue, and never narrower than the playing mark. */
const IndexCell = styled.span`
  display: flex;
  min-width: max(0.875rem, calc(var(--queue-digits, 2) * 1ch));
  flex-shrink: 0;
  justify-content: flex-end;
  ${textRole('caption')}
  font-variant-numeric: tabular-nums;
  color: var(--color-muted-foreground);
`

/** The bars stand on the lower edge of their box, so the box sits higher to center them. */
const CurrentMark = styled(PlayingMark)`
  margin-block-end: 0.1875rem;
  color: var(--color-foreground);
`

const TitleButton = styled.button`
  min-width: 0;
  flex: 1;
  text-align: left;
  background: none;
  border: none;
  padding: 0;
  border-radius: var(--radius-sm);
  color: inherit;
  ${focusVisibleRing}

  &:disabled {
    cursor: default;
  }
`

const TrackTitle = styled(ContentText)<{ $isCurrent: boolean }>`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  font-weight: ${({ $isCurrent }) => $isCurrent ? 500 : 400};
  color: ${({ $isCurrent }) =>
    $isCurrent
      ? 'var(--color-foreground)'
      : 'color-mix(in srgb, var(--color-foreground) 80%, transparent)'};
`

const TrackDetail = styled.span`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Duration = styled.span`
  flex-shrink: 0;
  ${textRole('mono-sm')}
  color: var(--color-muted-foreground);
`

const RemoveButton = styled(Button)`
  opacity: 0;
  flex-shrink: 0;

  ${Row}:hover &,
  &:focus-visible {
    opacity: 1;
  }

  @media (hover: none) {
    opacity: 1;
  }
`

/** The playing song cannot be removed. Its time stands below the others all the same. */
const RemoveSpace = styled.span`
  width: 1.5rem;
  flex-shrink: 0;
`

interface QueueRowProps {
  track: Track
  index: number
  isCurrent: boolean
  onPlay: (index: number) => void
  onRemove: (index: number) => void
}

export const QueueRow = memo(function QueueRow({
  track,
  index,
  isCurrent,
  onPlay,
  onRemove,
}: QueueRowProps) {
  const unavailable = track.available === false

  return (
    <Row>
      <IndexCell>
        {isCurrent ? (
          <CurrentMark />
        ) : (
          index + 1
        )}
      </IndexCell>

      <TitleButton disabled={unavailable} onClick={() => onPlay(index)}>
        <TrackTitle textRole="body-sm" text={track.title} language={track.albumLanguage} $isCurrent={isCurrent} />
        {(unavailable || track.artistName) && (
          <TrackDetail>
            {unavailable && 'Unavailable'}
            {unavailable && track.artistName && ' · '}
            {track.artistName && <ContentText textRole="caption" text={track.artistName} />}
          </TrackDetail>
        )}
      </TitleButton>

      <Duration>
        {track.duration ? formatDuration(track.duration) : '\u2014'}
      </Duration>

      {isCurrent ? <RemoveSpace /> : (
        <RemoveButton
          variant="ghost"
          size="icon-xs"
          onClick={() => onRemove(index)}
          aria-label={`Remove ${track.title}`}
        >
          <X size={12} />
        </RemoveButton>
      )}
    </Row>
  )
})
