import { useCallback, useLayoutEffect, useRef, useState, type KeyboardEvent } from 'react'
import { flushSync } from 'react-dom'
import { defaultRangeExtractor, useVirtualizer, type Range } from '@tanstack/react-virtual'
import { VisuallyHidden } from 'radix-ui'
import styled from 'styled-components'
import { PlaceButton } from '@/features/reader/components/place-entry'
import { CardLine } from '@/shared/components/media-cards'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import type { BookChapter, BookDetail } from '../api/types'
import { orderOf } from '../lib/book-order'
import { percent } from '../lib/book-state'

const ROW_HEIGHT = 40
/** Each level stands this much further in, down to the fourth. */
const INDENT = 16
const DEEPEST = 3

const Scroller = styled.div`
  flex: 1;
  min-height: 0;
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

const Contents = styled.div`
  display: flex;
  flex-direction: column;
  height: 100%;
  min-height: 0;
`

/** Stands over the shares, which would be taken for what is read of each chapter. */
const Head = styled.div`
  ${textRole('caption')}
  flex: none;
  padding: var(--space-sm) var(--space-md) 0;
  color: var(--color-muted-foreground);
  text-align: end;
`

const Title = styled(ContentText)`
  overflow-wrap: anywhere;
`

const Heading = styled(Title)`
  display: block;
  padding: var(--space-sm);
  color: var(--color-muted-foreground);
`

/** The chapter that a key leads to. A heading that leads nowhere is passed over. */
function chapterAfter(key: string, at: number, chapters: readonly BookChapter[]): number | undefined {
  const leads = ({ place }: BookChapter) => place !== null
  switch (key) {
    case 'ArrowDown': return chapters.findIndex((chapter, index) => index > at && leads(chapter))
    case 'ArrowUp': return chapters.findLastIndex((chapter, index) => index < at && leads(chapter))
    case 'Home': return chapters.findIndex(leads)
    case 'End': return chapters.findLastIndex(leads)
  }
}

interface BookContentsProps {
  book: BookDetail
  /** The index of the chapter that is in sight or that the member stopped in. */
  current: number | null
  /** @param byPointer whether a pointer chose the chapter, which leaves the focus to the pages */
  onChoose: (chapter: BookChapter, byPointer: boolean) => void
}

/** The chapters of a book, as one stop of the Tab key. */
export function BookContents({ book, current, onChoose }: BookContentsProps) {
  const { chapters, language } = book
  const scroller = useRef<HTMLDivElement>(null)
  const order = orderOf(book)
  /** Where a chapter begins, or null for what stands before the text and has no share to tell. */
  const shareOf = ({ place }: BookChapter) => {
    const share = percent(place ? order.shareOf(place) : 0)

    return share === percent(0) ? null : share
  }
  /** The chapter that has the focus. Without one, the Tab key leads to the current chapter. */
  const [focused, setFocused] = useState<number | null>(null)
  const tabbable = focused ?? current ?? chapters.findIndex(({ place }) => place !== null)
  const rangeExtractor = useCallback((range: Range) => {
    const inSight = defaultRangeExtractor(range)
    if (tabbable < 0 || inSight.includes(tabbable)) return inSight

    return [...inSight, tabbable].sort((one, other) => one - other)
  }, [tabbable])
  const rows = useVirtualizer({
    count: chapters.length,
    getScrollElement: () => scroller.current,
    estimateSize: () => ROW_HEIGHT,
    overscan: 8,
    rangeExtractor,
  })
  const opensAt = useRef(current)
  useLayoutEffect(() => {
    if (opensAt.current !== null) rows.scrollToIndex(opensAt.current, { align: 'center' })
  }, [rows])

  const onKeyDown = (event: KeyboardEvent) => {
    if (event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) return
    const next = chapterAfter(event.key, tabbable, chapters)
    if (next === undefined) return
    event.preventDefault()
    if (next === -1) return
    flushSync(() => setFocused(next))
    scroller.current?.querySelector<HTMLElement>(`[data-index='${next}'] > button`)?.focus()
  }

  return (
    <Contents>
      {chapters.some(chapter => shareOf(chapter) !== null) && <Head aria-hidden="true">Begins at</Head>}
      <Scroller
        ref={scroller}
        tabIndex={-1}
        onKeyDown={onKeyDown}
        onBlur={({ currentTarget, relatedTarget }) => { if (!currentTarget.contains(relatedTarget)) setFocused(null) }}
      >
        <Rows aria-label="Contents" style={{ height: rows.getTotalSize() }}>
          {rows.getVirtualItems().map(({ key, index, start }) => {
            const chapter = chapters[index]
            const { title, depth, place } = chapter
            const share = shareOf(chapter)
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
                    data-opens-here={index === tabbable || undefined}
                    tabIndex={index === tabbable ? 0 : -1}
                    onFocus={() => setFocused(index)}
                    onClick={({ detail }) => onChoose(chapter, detail > 0)}
                  >
                    <Title text={title} language={language} textRole="body-sm" />
                    {share !== null && <Share><VisuallyHidden.Root>begins at</VisuallyHidden.Root> {share}</Share>}
                  </Chapter>
                ) : <Heading text={title} language={language} textRole="body-sm" style={indent} />}
              </Row>
            )
          })}
        </Rows>
      </Scroller>
    </Contents>
  )
}
