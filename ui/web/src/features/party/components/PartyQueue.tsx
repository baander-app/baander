import { useId, useRef, useState, type ReactNode } from 'react'
import { useNavigate } from 'react-router-dom'
import styled from 'styled-components'
import { useVirtualizer } from '@tanstack/react-virtual'
import { X } from 'lucide-react'
import type { PartySessionResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { SortableContainer, SortableItem } from '@/shared/components/ui/dnd-sortable'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { currentQueueItem, waitingItems, type PartyQueueItem } from '../party-state'
import { moveQueueItem, removeQueueItem, steerParty } from '../services/party-actions'
import { usePartyViewStore } from '../stores/party-view-store'
import {
  Actions,
  ErrorText,
  ItemDetail,
  ItemList,
  ItemName,
  ItemRow,
  ItemText,
  Muted,
  PanelSection,
  SectionLabel,
} from './party-styles'

/** Past this many waiting items the list renders only the rows in view. */
const VIRTUALIZE_AFTER = 50
const ROW_ESTIMATE_PX = 48

const Scroller = styled.div`
  height: 24rem;
  position: relative;
  overflow-y: auto;
`

const VirtualCanvas = styled.div`
  position: relative;
  width: 100%;
`

const VirtualRow = styled.div`
  position: absolute;
  top: 0;
  left: 0;
  width: 100%;
`

const SortableRow = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-height: 3rem;
  min-width: 0;
  padding: var(--space-xs) var(--space-sm) var(--space-xs) 0;
`

/** Where a reorder put the item it moved, as its place among the waiting items. */
function movedItem(before: readonly string[], after: readonly string[]): { id: string; index: number } | null {
  const first = before.findIndex((id, index) => after[index] !== id)
  if (first === -1) {
    return null
  }
  // An item moved down shifts the items it passed up by one place.
  const id = after[first] === before[first + 1] ? before[first] : after[first]
  return {
    id,
    index: after.indexOf(id),
  }
}

function QueueItemText({ item }: { item: PartyQueueItem }) {
  const { t } = useTranslation()
  const interfaceLanguage = useInterfaceLanguage()
  return (
    <ItemText>
      <ItemName element="span" textRole="body-sm" text={item.title} />
      {item.subtitle !== null && <ItemDetail element="span" textRole="caption" text={item.subtitle} />}
      {item.addedByName !== null && (
        <ItemDetail
          element="span"
          textRole="caption"
          language={interfaceLanguage}
          text={t(item.addedBy === null ? 'party.queue.addedByFormer' : 'party.queue.addedBy', { name: item.addedByName })}
        />
      )}
      {item.mediaId === null && <Muted>{t('party.queue.unavailable')}</Muted>}
    </ItemText>
  )
}

interface PartyQueueProps {
  party: PartySessionResource
  /** The host reorders and removes waiting items. */
  isHost: boolean
  /** The host, or everyone while control is shared, skips the current item. */
  canControl: boolean
}

/** A local order shown from a reorder until the party state after it arrives. */
interface PendingOrder {
  revision: number
  ids: string[]
}

export function PartyQueue({ party, isHost, canControl }: PartyQueueProps) {
  const { t } = useTranslation()
  const navigate = useNavigate()
  const labelId = useId()
  const scrollRef = useRef<HTMLDivElement>(null)
  const [pendingOrder, setPendingOrder] = useState<PendingOrder | null>(null)
  const [failed, setFailed] = useState(false)
  const current = currentQueueItem(party)
  const waiting = waitingItems(party)
  const ids = pendingOrder?.revision === party.revision ? pendingOrder.ids : waiting.map(item => item.publicId)
  const byId = new Map(waiting.map(item => [item.publicId, item]))
  const shown = ids.flatMap(id => byId.get(id) ?? [])
  const virtualized = shown.length > VIRTUALIZE_AFTER

  const virtualizer = useVirtualizer({
    count: virtualized ? shown.length : 0,
    getScrollElement: () => scrollRef.current,
    estimateSize: () => ROW_ESTIMATE_PX,
    overscan: 8,
  })

  const attempt = async (action: () => Promise<void>) => {
    setFailed(false)
    try {
      await action()
    } catch {
      setPendingOrder(null)
      setFailed(true)
    }
  }

  const reorder = (after: string[]) => {
    const moved = movedItem(ids, after)
    if (moved === null) {
      return
    }
    setPendingOrder({
      revision: party.revision,
      ids: after,
    })
    return attempt(() => moveQueueItem(party.publicId, moved.id, moved.index))
  }

  const addToParty = () => {
    usePartyViewStore.getState().closeSheet()
    navigate(party.kind === 'jam' ? '/music/albums' : '/movies')
  }

  const row = (item: PartyQueueItem): ReactNode => {
    const content = (
      <>
        <QueueItemText item={item} />
        {isHost && (
          <Button
            variant="ghost"
            size="icon-xs"
            aria-label={t('party.queue.remove', { title: item.title })}
            onClick={() => attempt(() => removeQueueItem(party.publicId, item.publicId))}
          >
            <X />
          </Button>
        )}
      </>
    )
    if (!isHost) {
      return <ItemRow key={item.publicId} as="div" role="listitem">{content}</ItemRow>
    }
    return (
      <SortableItem
        key={item.publicId}
        id={item.publicId}
        showHandle
        handleLabel={t('party.queue.reorder', { title: item.title })}
      >
        <SortableRow role="listitem">{content}</SortableRow>
      </SortableItem>
    )
  }

  const rows = virtualized ? (
    <Scroller ref={scrollRef}>
      <VirtualCanvas style={{ height: virtualizer.getTotalSize() }}>
        {virtualizer.getVirtualItems().map(virtual => (
          <VirtualRow
            key={shown[virtual.index].publicId}
            ref={virtualizer.measureElement}
            data-index={virtual.index}
            style={{ transform: `translateY(${virtual.start}px)` }}
          >
            {row(shown[virtual.index])}
          </VirtualRow>
        ))}
      </VirtualCanvas>
    </Scroller>
  ) : shown.map(row)

  return (
    <PanelSection aria-labelledby={labelId}>
      <SectionLabel id={labelId}>{t('party.queue.title')}</SectionLabel>

      {current !== null && (
        <ItemList aria-label={t('party.queue.nowPlaying')}>
          <ItemRow>
            <QueueItemText item={current} />
            {canControl && (
              <Button size="xs" variant="outline" onClick={() => attempt(() => steerParty(party.publicId, 'skip'))}>
                {t('party.queue.skip')}
              </Button>
            )}
          </ItemRow>
        </ItemList>
      )}

      {shown.length === 0 ? (
        <Actions>
          <Muted>{t('party.queue.empty')}</Muted>
          <Button size="sm" variant="ghost" onClick={addToParty}>{t('party.queue.add')}</Button>
        </Actions>
      ) : (
        <div role="list" aria-label={t('party.queue.upNext')}>
          {isHost ? (
            <SortableContainer items={ids} onReorder={after => reorder(after.map(String))}>{rows}</SortableContainer>
          ) : rows}
        </div>
      )}

      {failed && <ErrorText role="alert">{t('party.actionFailed')}</ErrorText>}
    </PanelSection>
  )
}
