import styled from 'styled-components'
import { useCallback } from 'react'
import { usePlayerStore } from '@/features/player/stores/player-store'
import { Button } from '@/shared/components/ui/button'
import { SortableContainer, SortableItem } from '@/shared/components/ui/dnd-sortable'
import { QueueRow } from './QueueRow'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'

const ClearButton = styled(Button)`
  color: var(--color-muted-foreground);
`

const StyledSortableList = styled(SortableContainer)`
  display: flex;
  flex-direction: column;
  gap: 0.125rem;
`

/** The current track cannot be moved, so its row keeps the width of the handle that the others have. */
const QueueItem = styled(SortableItem)<{ $current: boolean }>`
  padding-inline-start: ${({ $current }) => $current ? '1.375rem' : 0};
`

const Container = styled.div<{ $digits: number }>`
  --queue-digits: ${({ $digits }) => $digits};
  display: flex;
  flex-direction: column;
  gap: 0.5rem;
`

const HeaderRow = styled.div`
  display: flex;
  align-items: center;
  justify-content: space-between;
`

const TrackCount = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const EmptyState = styled.div`
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.5rem;
  padding: 3rem 0;
`

const EmptyTitle = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const EmptySubtitle = styled.p`
  margin: 0;
  ${textRole('caption')}
  color: color-mix(in srgb, var(--color-muted-foreground) 70%, transparent);
`

const noop = () => {}

export function QueueTab() {
  const { t } = useTranslation()
  const queue = usePlayerStore((s) => s.queue)
  const currentIndex = usePlayerStore((s) => s.currentIndex)
  const removeFromQueue = usePlayerStore((s) => s.removeFromQueue)
  const playTrack = usePlayerStore((s) => s.playTrack)
  const clearQueue = usePlayerStore((s) => s.clearQueue)
  const reorderQueue = usePlayerStore((s) => s.reorderQueue)

  const handlePlay = useCallback(
    (track: Parameters<typeof playTrack>[0]) => playTrack(track),
    [playTrack],
  )

  const handleRemove = useCallback(
    (index: number) => removeFromQueue(index),
    [removeFromQueue],
  )

  if (queue.length === 0) {
    return (
      <EmptyState>
        <EmptyTitle>Queue is empty</EmptyTitle>
        <EmptySubtitle>Double-click a track or album to start playing</EmptySubtitle>
      </EmptyState>
    )
  }

  return (
    <Container $digits={String(queue.length).length}>
      <HeaderRow>
        <TrackCount>{t('catalog.trackCount', { count: queue.length })}</TrackCount>
        <ClearButton variant="ghost" size="xs" onClick={clearQueue}>
          Clear all
        </ClearButton>
      </HeaderRow>

      <StyledSortableList
        items={queue.map((t) => t.publicId)}
        direction="vertical"
        onReorder={noop}
        dndContextProps={{
          collisionDetection: undefined,
          onDragEnd: (event) => {
            const { active, over } = event
            if (over && active.id !== over.id) {
              const fromIndex = queue.findIndex((t) => t.publicId === active.id)
              const toIndex = queue.findIndex((t) => t.publicId === over.id)
              reorderQueue(fromIndex, toIndex)
            }
          },
        }}
      >
        {queue.map((track, index) => (
          <QueueItem
            key={`${track.publicId}-${index}`}
            id={track.publicId}
            $current={currentIndex === index}
            showHandle={currentIndex !== index}
            handleLabel={`Move ${track.title}`}
            disabled={currentIndex === index}
          >
            <QueueRow
              track={track}
              index={index}
              isCurrent={currentIndex === index}
              onPlay={handlePlay}
              onRemove={handleRemove}
            />
          </QueueItem>
        ))}
      </StyledSortableList>
    </Container>
  )
}
