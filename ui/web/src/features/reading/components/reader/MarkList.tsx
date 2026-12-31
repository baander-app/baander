import { useRef } from 'react'
import { useVirtualizer } from '@tanstack/react-virtual'
import styled from 'styled-components'
import { VideoActionMenu } from '@/features/catalog/components/VideoActionMenu'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage } from '@/shared/components/page-layout'
import { Skeleton } from '@/shared/components/ui/skeleton'
import type { PageMark } from '../../api/types'
import { markMenu, type PageMarks } from '../../hooks/use-page-marks'
import { useFocusAfterRemoval } from '../../hooks/use-focus-after-removal'
import { isHighlight, markLabel, markName } from '../../lib/page-marks'
import { MarkLines } from '../MarkLines'
import { PageButton, PageNumber } from './page-entry'

const PLAIN_ROW = 44
const ROW_WITH_NOTE = 84
const ROW_OF_HIGHLIGHT = 124

const Scroller = styled.div`
  height: 100%;
  overflow-y: auto;
  padding: var(--space-sm) 0;
`

const Edge = styled.div`
  padding: var(--space-md);
`

const Rows = styled.ol`
  position: relative;
  margin: 0;
  padding: 0;
  list-style: none;
`

const Row = styled.li`
  position: absolute;
  inset-inline: var(--space-sm);
  top: 0;
  padding-bottom: 2px;
`

const Mark = styled(VideoActionMenu)`
  gap: 0;
  align-items: flex-start;

  @media (pointer: coarse) {
    > :last-child {
      width: 2.75rem;
      height: 2.75rem;
    }
  }
`

const LoadingMark = styled(Skeleton)`
  width: 100%;
  height: 4rem;
`

interface MarkListProps {
  marks: PageMarks
  /** Stands in the place of the list while it is empty. */
  emptyText: string
  /** The pages that the reader shows. */
  shown: readonly number[]
  onChoose: (mark: PageMark, byPointer: boolean) => void
  onWriteNote: (mark: PageMark) => void
  onLoseFocus: () => void
}

function heightOf(mark: PageMark): number {
  if (isHighlight(mark)) return ROW_OF_HIGHLIGHT

  return mark.note === null ? PLAIN_ROW : ROW_WITH_NOTE
}

/** The member's bookmarks and highlights in the open issue, in the order of its pages. */
export function MarkList({ marks: listed, emptyText, shown, onChoose, onWriteNote, onLoseFocus }: MarkListProps) {
  const { marks, isPending, isLoadingError, refetch, remove } = listed
  const scroller = useRef<HTMLDivElement>(null)
  const rows = useVirtualizer({
    count: marks.length,
    getScrollElement: () => scroller.current,
    getItemKey: index => marks[index].publicId,
    estimateSize: index => heightOf(marks[index]),
    overscan: 6,
  })
  useFocusAfterRemoval(marks.map(({ publicId }) => publicId), index => {
    const next = scroller.current?.querySelector<HTMLElement>(`[data-mark='${marks[index]?.publicId}']`)
    if (next) next.focus()
    else onLoseFocus()
  })

  if (marks.length === 0) {
    return (
      <Edge>
        {isPending && <div role="status" aria-label="Loading the bookmarks"><LoadingMark /></div>}
        {isLoadingError && <RetryNotice message="The bookmarks could not be loaded." retry={refetch} />}
        {!isPending && !isLoadingError && <PageMessage role="status">{emptyText}</PageMessage>}
      </Edge>
    )
  }

  return (
    <Scroller ref={scroller}>
      <Rows aria-label="Bookmarks" style={{ height: rows.getTotalSize() }}>
        {rows.getVirtualItems().map(({ key, index, start }) => {
          const mark = marks[index]

          return (
            <Row
              key={key}
              ref={rows.measureElement}
              data-index={index}
              aria-setsize={marks.length}
              aria-posinset={index + 1}
              style={{ transform: `translateY(${start}px)` }}
            >
              <Mark
                label={`Actions for the ${markName(mark)}`}
                actions={markMenu(mark, () => onWriteNote(mark), () => remove(mark))}
              >
                <PageButton
                  variant="ghost"
                  aria-current={shown.includes(mark.page) ? 'page' : undefined}
                  aria-label={isHighlight(mark) ? markLabel(mark) : undefined}
                  data-mark={mark.publicId}
                  data-opens-here={index === 0 || undefined}
                  onClick={({ detail }) => onChoose(mark, detail > 0)}
                >
                  <PageNumber>Page {mark.page}</PageNumber>
                  <MarkLines mark={mark} />
                </PageButton>
              </Mark>
            </Row>
          )
        })}
      </Rows>
    </Scroller>
  )
}
