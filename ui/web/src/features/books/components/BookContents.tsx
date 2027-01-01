import { useLayoutEffect, useRef } from 'react'
import { useVirtualizer } from '@tanstack/react-virtual'
import styled from 'styled-components'
import { PlaceButton } from '@/features/reader/components/place-entry'
import { CardLine } from '@/shared/components/media-cards'
import { ContentText } from '@/shared/typography'
import type { BookChapter, BookDetail } from '../api/types'
import { orderOf } from '../lib/book-order'
import { percent } from '../lib/book-state'

const ROW_HEIGHT = 40
/** Each level stands this much further in, down to the fourth. */
const INDENT = 16
const DEEPEST = 3

const Scroller = styled.div`
  height: 100%;
  position: relative;
  overflow-y: auto;
  padding: var(--space-sm) 0;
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

const Chapter = styled(PlaceButton)`
  grid-template-columns: minmax(0, 1fr) auto;
  align-items: baseline;
  gap: var(--space-sm);
`

const Share = styled(CardLine)`
  font-variant-numeric: tabular-nums;
`

const Title = styled(ContentText)`
  overflow-wrap: anywhere;
`

const Heading = styled(Title)`
  display: block;
  padding: var(--space-sm);
  color: var(--color-muted-foreground);
`

interface BookContentsProps {
  book: BookDetail
  /** The index of the chapter that is in sight or that the member stopped in. */
  current: number | null
  /** @param byPointer whether a pointer chose the chapter, which leaves the focus to the pages */
  onChoose: (chapter: BookChapter, byPointer: boolean) => void
}

/** The chapters of a book. The list opens with the current one in the middle. */
export function BookContents({ book, current, onChoose }: BookContentsProps) {
  const { chapters, language } = book
  const scroller = useRef<HTMLDivElement>(null)
  const order = orderOf(book)
  const rows = useVirtualizer({
    count: chapters.length,
    getScrollElement: () => scroller.current,
    estimateSize: () => ROW_HEIGHT,
    overscan: 8,
  })
  const opensAt = useRef(current)
  useLayoutEffect(() => {
    if (opensAt.current !== null) rows.scrollToIndex(opensAt.current, { align: 'center' })
  }, [rows])

  return (
    <Scroller ref={scroller}>
      <Rows aria-label="Contents" style={{ height: rows.getTotalSize() }}>
        {rows.getVirtualItems().map(({ key, index, start }) => {
          const chapter = chapters[index]
          const { title, depth, place } = chapter
          const indent = { paddingInlineStart: `calc(var(--space-sm) + ${Math.min(depth, DEEPEST) * INDENT}px)` }

          return (
            <Row
              key={key}
              ref={rows.measureElement}
              data-index={index}
              aria-setsize={chapters.length}
              aria-posinset={index + 1}
              style={{ transform: `translateY(${start}px)` }}
            >
              {place ? (
                <Chapter
                  variant="ghost"
                  style={indent}
                  aria-current={index === current ? 'location' : undefined}
                  data-opens-here={index === (current ?? 0) || undefined}
                  onClick={({ detail }) => onChoose(chapter, detail > 0)}
                >
                  <Title text={title} language={language} textRole="body-sm" />
                  <Share>{percent(order.shareOf(place))}</Share>
                </Chapter>
              ) : <Heading text={title} language={language} textRole="body-sm" style={indent} />}
            </Row>
          )
        })}
      </Rows>
    </Scroller>
  )
}
