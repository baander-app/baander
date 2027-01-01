import { useRef } from 'react'
import { useVirtualizer } from '@tanstack/react-virtual'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/shared/components/ui/dialog'
import { focusVisibleRing, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useEndList } from '../api/hooks'
import type { RefusedPodcast } from '../api/types'

/** A name and a message of one line each, until a row is measured. */
const ROW_HEIGHT = 46
const ROW_GAP = 16

/** Keeps a title of a full line clear of the button that closes the dialog. */
const Title = styled(DialogTitle)`
  padding-inline-end: var(--space-lg);
`

const Scroller = styled.div`
  max-height: min(50dvh, 24rem);
  min-width: 0;
  position: relative;
  overflow-y: auto;
  ${focusVisibleRing}
`

const Rows = styled.ul`
  position: relative;
  margin: 0;
  padding: 0;
  list-style: none;
`

const Row = styled.li`
  position: absolute;
  inset-inline: 0;
  top: 0;
  display: grid;
`

const Name = styled(ContentText)`
  font-weight: 500;
`

const Reason = styled.span`
  ${textRole('body-sm')}
  color: var(--color-muted-foreground);
`

interface RefusedPodcastsDialogProps {
  podcasts: RefusedPodcast[]
  onClose: () => void
  restoreFocus: () => void
}

/** The podcasts of the member's lists that the server did not subscribe to, each with the reason. */
export function RefusedPodcastsDialog({ podcasts, onClose, restoreFocus }: RefusedPodcastsDialogProps) {
  const removeNote = useEndList('refused')
  const scroller = useRef<HTMLDivElement>(null)
  const rows = useVirtualizer({
    count: podcasts.length,
    getScrollElement: () => scroller.current,
    estimateSize: () => ROW_HEIGHT,
    gap: ROW_GAP,
    overscan: 6,
  })

  return (
    <Dialog open onOpenChange={(open) => { if (!open) onClose() }}>
      <DialogContent
        aria-describedby={undefined}
        onCloseAutoFocus={(event) => {
          event.preventDefault()
          restoreFocus()
        }}
      >
        <DialogHeader><Title>Podcasts that could not be added</Title></DialogHeader>
        {/* In the tab order for the arrow keys, which scroll it, and first, so that no press removes the note unread. */}
        <Scroller ref={scroller} role="region" aria-label="Podcasts" tabIndex={0}>
          <Rows style={{ height: rows.getTotalSize() }}>
            {rows.getVirtualItems().map(({ key, index, start }) => (
              <Row
                key={key}
                ref={rows.measureElement}
                data-index={index}
                aria-setsize={podcasts.length}
                aria-posinset={index + 1}
                style={{ transform: `translateY(${start}px)` }}
              >
                <Name text={podcasts[index].name} textRole="body" />
                <Reason>{podcasts[index].message}</Reason>
              </Row>
            ))}
          </Rows>
        </Scroller>
        <DialogFooter>
          <Button type="button" variant="outline" onClick={removeNote}>Remove this note</Button>
          <Button type="button" onClick={onClose}>Close</Button>
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
