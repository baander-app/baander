import styled, { css } from 'styled-components'
import { memo } from 'react'
import { X } from 'lucide-react'
import type { Track } from '@/features/player/stores/player-store'
import { PlayingMark } from '@/shared/components/playing-mark'
import { Button } from '@/shared/components/ui/button'
import { formatDuration } from '@/shared/utils/format-duration'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const Row = styled.div`
  display: flex;
  min-width: 0;
  width: 100%;
  align-items: center;
  gap: 0.5rem;
  border-radius: var(--radius-md);
  padding: 0.375rem 0.25rem;
  ${textRole('body-sm')}
  transition: background-color 60ms ease-out;

  &:hover {
    background-color: color-mix(in srgb, var(--color-highlight) 50%, transparent);
  }
`

const IndexCell = styled.span`
  width: 1.25rem;
  flex-shrink: 0;
  text-align: right;
  ${textRole('caption')}
  font-variant-numeric: tabular-nums;
  color: var(--color-muted-foreground);
`

const CurrentMark = styled(PlayingMark)`
  vertical-align: middle;
  color: var(--color-foreground);
`

const TitleButton = styled.button`
  min-width: 0;
  flex: 1;
  text-align: left;
  background: none;
  border: none;
  padding: 0;
  cursor: pointer;
  color: inherit;
`

const trackTitleStyles = css`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const TrackTitle = styled.p<{ $isCurrent: boolean }>`
  ${trackTitleStyles}
  color: ${({ $isCurrent }) =>
    $isCurrent
      ? 'var(--color-foreground)'
      : 'color-mix(in srgb, var(--color-foreground) 80%, transparent)'};
`

const TitleText = styled(ContentText)<{ $isCurrent: boolean }>`
  font-weight: ${({ $isCurrent }) => $isCurrent ? 500 : 400};
`

const TrackArtist = styled(ContentText)`
  display: block;
  ${trackTitleStyles}
  color: var(--color-muted-foreground);
`

const Duration = styled.span`
  ${textRole('timecode')}
  color: var(--color-muted-foreground);
`

const RemoveButton = styled(Button)`
  opacity: 0;
  flex-shrink: 0;

  ${Row}:hover & {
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
  onPlay: (track: Track) => void
  onRemove: (index: number) => void
}

export const QueueRow = memo(function QueueRow({
  track,
  index,
  isCurrent,
  onPlay,
  onRemove,
}: QueueRowProps) {
  return (
    <Row>
      <IndexCell>
        {isCurrent ? (
          <CurrentMark />
        ) : (
          index + 1
        )}
      </IndexCell>

      <TitleButton disabled={track.available === false} onClick={() => onPlay(track)}>
        <TrackTitle $isCurrent={isCurrent}>
          <TitleText textRole="body-sm" text={track.title} language={track.albumLanguage} $isCurrent={isCurrent} />
          {track.available === false && <span> · Unavailable</span>}
        </TrackTitle>
        <TrackArtist textRole="caption" text={track.artistName ?? ''} />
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
