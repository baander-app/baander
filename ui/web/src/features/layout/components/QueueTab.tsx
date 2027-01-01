import styled from 'styled-components'
import { useMemo } from 'react'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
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

/** One ID for each place in the queue: a song can stand in it several times. */
function placeIds(queue: Track[]): string[] {
  const copies = new Map<string, number>()
  return queue.map(({ publicId }) => {
    const copy = (copies.get(publicId) ?? 0) + 1
    copies.set(publicId, copy)
    return `${publicId} ${copy}`
  })
}

export function QueueTab() {
  const { t } = useTranslation()
  const queue = usePlayerStore((s) => s.queue)
  const currentIndex = usePlayerStore((s) => s.currentIndex)
  const removeFromQueue = usePlayerStore((s) => s.removeFromQueue)
  const playQueueIndex = usePlayerStore((s) => s.playQueueIndex)
  const clearQueue = usePlayerStore((s) => s.clearQueue)
  const reorderQueue = usePlayerStore((s) => s.reorderQueue)

  const ids = useMemo(() => placeIds(queue), [queue])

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
        items={ids}
        direction="vertical"
        onReorder={noop}
        dndContextProps={{
          collisionDetection: undefined,
          onDragEnd: (event) => {
            const { active, over } = event
            if (over && active.id !== over.id) {
              reorderQueue(ids.indexOf(String(active.id)), ids.indexOf(String(over.id)))
            }
          },
        }}
      >
        {queue.map((track, index) => (
          <QueueItem
            key={ids[index]}
            id={ids[index]}
            $current={currentIndex === index}
            showHandle={currentIndex !== index}
            handleLabel={`Move ${track.title}`}
            disabled={currentIndex === index}
          >
            <QueueRow
              track={track}
              index={index}
              isCurrent={currentIndex === index}
              onPlay={playQueueIndex}
              onRemove={removeFromQueue}
            />
          </QueueItem>
        ))}
      </StyledSortableList>
    </Container>
  )
}
