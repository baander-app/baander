import { useEffect, useEffectEvent, useRef, type ReactNode } from 'react'
import { useVirtualizer } from '@tanstack/react-virtual'
import styled from 'styled-components'
import { VideoActionMenu } from '@/features/catalog/components/VideoActionMenu'
import { RetryNotice } from '@/shared/components/load-notices'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useFocusAfterRemoval } from '../hooks/use-focus-after-removal'
import { copyWords } from '../lib/copy-text'
import { markMenu } from '../lib/mark-notices'
import type { MemberMark } from '../lib/marks'
import type { WordsByPointer } from '../lib/no-marks-yet'
import { MarkLines } from './MarkLines'
import { NoMarksYet } from './NoMarksYet'
import { PlaceButton } from './place-entry'

const PLAIN_ROW = 44
const ROW_WITH_NOTE = 84
const ROW_WITH_PICTURE = 64
const ROW_OF_HIGHLIGHT = 124

const Marks = styled.div`
  display: flex;
  flex-direction: column;
  height: 100%;
`

const Head = styled.div`
  display: flex;
  justify-content: flex-end;
  padding: var(--space-xs) var(--space-sm) 0;

  @media (pointer: coarse) { > * { min-height: 2.75rem; } }
`

const Scroller = styled.div`
  position: relative;
  flex: 1;
  min-height: 0;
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

const Actions = styled(VideoActionMenu)`
  gap: 0;
  align-items: flex-start;

  @media (pointer: coarse) {
    > :last-child {
      width: 2.75rem;
      height: 2.75rem;
    }
  }
`

const WithPicture = styled.span`
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: center;
  gap: var(--space-md);
`

const LoadingMark = styled(Skeleton)`
  width: 100%;
  height: 4rem;
`

interface MarkNames {
  /** What stands above the mark. */
  place: ReactNode
  /** The mark in the words of a button, such as "bookmark of page 12". */
  name: string
  /** What a screen reader hears of a highlight, whose color says nothing to it. */
  label?: string
  /** What tells a bookmark from the others where its place alone does not. */
  picture?: ReactNode
}

interface MarkListProps<Mark extends MemberMark> {
  marks: readonly Mark[]
  isPending: boolean
  isLoadingError: boolean
  refetch: () => unknown
  remove: (mark: Mark) => void
  /** Stands in the place of the list while it is empty. */
  emptyText: WordsByPointer
  /** All marks with their places, for the clipboard. */
  asText: () => string
  namesOf: (mark: Mark) => MarkNames
  isShown: (mark: Mark) => boolean
  /** @param byPointer whether a pointer chose the mark, which leaves the focus to the pages */
  onChoose: (mark: Mark, byPointer: boolean) => void
  onWriteNote: (mark: Mark) => void
  onLoseFocus: () => void
  /** Hears the ids of the marks that are in sight or near it. */
  onDraw?: (markIds: readonly string[]) => void
}

function heightOf({ kind, note }: MemberMark, hasPicture: boolean): number {
  if (kind === 'highlight') return ROW_OF_HIGHLIGHT
  if (hasPicture) return ROW_WITH_PICTURE

  return note === null ? PLAIN_ROW : ROW_WITH_NOTE
}

/** The member's bookmarks and highlights in what is open, in its order. */
export function MarkList<Mark extends MemberMark>({
  marks,
  isPending,
  isLoadingError,
  refetch,
  remove,
  emptyText,
  asText,
  namesOf,
  isShown,
  onChoose,
  onWriteNote,
  onLoseFocus,
  onDraw,
}: MarkListProps<Mark>) {
  const scroller = useRef<HTMLDivElement>(null)
  const rows = useVirtualizer({
    count: marks.length,
    getScrollElement: () => scroller.current,
    getItemKey: index => marks[index].publicId,
    estimateSize: index => heightOf(marks[index], Boolean(namesOf(marks[index]).picture)),
    overscan: 6,
  })
  const drawn = rows.getVirtualItems()
  const tellDrawn = useEffectEvent(() => onDraw?.(drawn.map(({ index }) => marks[index].publicId)))
  const drawnMarks = drawn.map(({ key }) => key).join()
  useEffect(() => tellDrawn(), [drawnMarks])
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
        {!isPending && !isLoadingError && <NoMarksYet words={emptyText} />}
      </Edge>
    )
  }

  return (
    <Marks>
      <Head>
        <Button variant="ghost" size="sm" onClick={() => copyWords(asText())}>Copy all</Button>
      </Head>
      <Scroller ref={scroller}>
      <Rows aria-label="Bookmarks" style={{ height: rows.getTotalSize() }}>
        {drawn.map(({ key, index, start }) => {
          const mark = marks[index]
          const { place, name, label, picture } = namesOf(mark)

          return (
            <Row
              key={key}
              ref={rows.measureElement}
              data-index={index}
              aria-setsize={marks.length}
              aria-posinset={index + 1}
              style={{ transform: `translateY(${start}px)` }}
            >
              <Actions
                label={`Actions for the ${name}`}
                actions={markMenu(mark, () => onWriteNote(mark), () => remove(mark))}
              >
                <PlaceButton
                  variant="ghost"
                  aria-current={isShown(mark) ? 'page' : undefined}
                  aria-label={label}
                  data-mark={mark.publicId}
                  data-opens-here={index === 0 || undefined}
                  onClick={({ detail }) => onChoose(mark, detail > 0)}
                >
                  {picture ? <WithPicture>{picture}{place}</WithPicture> : place}
                  <MarkLines mark={mark} />
                </PlaceButton>
              </Actions>
            </Row>
          )
        })}
      </Rows>
      </Scroller>
    </Marks>
  )
}
