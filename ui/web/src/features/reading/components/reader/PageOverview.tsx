import { useCallback, useLayoutEffect, useMemo, useRef, useState, type KeyboardEvent } from 'react'
import { flushSync } from 'react-dom'
import { defaultRangeExtractor, useVirtualizer, type Range } from '@tanstack/react-virtual'
import styled from 'styled-components'
import { BookmarkSign } from '@/features/reader/components/BookmarkSign'
import type { Size } from '@/features/reader/lib/geometry'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import type { SmallPictures } from '../../services/small-pictures'
import { useSmallPicture, useSmallPictures } from '../../services/use-page-pictures'
import {
  cellsOfRow,
  COLUMN_GAP,
  ENTRY_EDGE,
  overviewGrid,
  pageInRow,
  pagesInNeed,
  pictureSize,
  rowCount,
  rowHeight,
  rowOf,
  rowStart,
} from './overview-grid'
import { invertedPaper, PaperTint } from './page-paper'
import type { PageSizes } from './page-spreads'
import { sideOfNext } from './reader-state'

/** Rows drawn above and below those in sight, whose pictures are loaded too. */
const ROWS_NEAR = 3

const EDGE = 16

const Scroller = styled.div`
  height: 100%;
  position: relative;
  overflow-y: auto;
  overflow-anchor: none;
  scrollbar-gutter: stable;
  padding: 0 var(--space-md);
`

const Rows = styled.ol`
  position: relative;
  margin: 0;
  padding: 0;
  list-style: none;
`

const Cell = styled.li`
  position: absolute;
  top: 0;
  left: 0;
  display: grid;
  align-content: start;
`

const Entry = styled(Button)`
  display: grid;
  width: 100%;
  height: auto;
  justify-items: center;
  gap: var(--space-xs);
  padding: ${ENTRY_EDGE - 1}px;
  white-space: normal;

  &:hover { background-color: var(--color-hover); }
  &[aria-current] { background-color: var(--color-selected); }
`

/** The place keeps the page's proportions whether the picture is there or not. */
const Place = styled.span`
  position: relative;
  isolation: isolate;
  display: block;
  outline: 1px solid var(--color-border);
  background-color: var(--color-muted);
`

const Picture = styled.img`
  display: block;
  width: 100%;
  height: 100%;
  ${invertedPaper}
`

const Number = styled.span`
  ${textRole('mono-sm')}

  [aria-current] > & { font-weight: 600; }
`

const Sign = styled.span`
  position: absolute;
  top: 0;
  right: 6px;
`

interface SmallPageProps {
  pictures: SmallPictures
  page: number
  size: Size
  bookmarked: boolean
  hasNote: boolean
}

function SmallPage({ pictures, page, size, bookmarked, hasNote }: SmallPageProps) {
  const src = useSmallPicture(pictures, page)

  return (
    <Place style={size}>
      {src && <Picture src={src} alt="" draggable={false} />}
      {src && <PaperTint />}
      {bookmarked && <Sign><BookmarkSign scale={0.6} hasNote={hasNote} /></Sign>}
    </Place>
  )
}

interface PageOverviewProps {
  issueId: string
  pageCount: number
  pageSizes: PageSizes
  /** Whether each line of pages begins at its right end. */
  rightToLeft: boolean
  /** The pages that stand side by side in the reader, or null where each stands alone. */
  spreads: readonly (readonly number[])[] | null
  /** The pages that the reader shows. */
  shown: readonly number[]
  isBookmarked: (page: number) => boolean
  /** Whether the bookmark of a page has a note. */
  hasNote: (page: number) => boolean
  /** @param byPointer whether a pointer chose the page, which leaves the focus to the pages */
  onChoose: (page: number, byPointer: boolean) => void
}

/** Small pictures of all pages. One page at a time is in the tab order, and the arrow keys lead to the others. */
export function PageOverview({
  issueId,
  pageCount,
  pageSizes,
  rightToLeft,
  spreads,
  shown,
  isBookmarked,
  hasNote,
  onChoose,
}: PageOverviewProps) {
  const scroller = useRef<HTMLDivElement>(null)
  const [width, setWidth] = useState(0)
  /** The page that has the focus. Without one, the Tab key leads to the shown page. */
  const [focused, setFocused] = useState<number | null>(null)
  const tabbable = focused ?? shown[0]
  const grid = useMemo(() => overviewGrid(width, pageCount, spreads), [width, pageCount, spreads])
  const tabbableRow = rowOf(tabbable, grid)
  const rangeExtractor = useCallback((range: Range) => (
    [...new Set([...defaultRangeExtractor(range), tabbableRow])].sort((one, other) => one - other)
  ), [tabbableRow])
  // Rows of another grid are other rows, so that no height of the former one is kept.
  const getItemKey = useCallback((row: number) => `${grid.cellWidth}:${cellsOfRow(row, grid).join()}`, [grid])
  const rows = useVirtualizer({
    count: width > 0 ? rowCount(grid) : 0,
    getScrollElement: () => scroller.current,
    estimateSize: row => rowHeight(row, grid, pageSizes),
    getItemKey,
    paddingStart: EDGE,
    paddingEnd: EDGE,
    overscan: ROWS_NEAR,
    rangeExtractor,
  })

  useLayoutEffect(() => {
    const element = scroller.current
    if (!element) return
    const measure = () => {
      const { paddingLeft, paddingRight } = getComputedStyle(element)
      setWidth(element.clientWidth - (parseFloat(paddingLeft) || 0) - (parseFloat(paddingRight) || 0))
    }
    const observer = new ResizeObserver(measure)
    measure()
    observer.observe(element)

    return () => observer.disconnect()
  }, [])

  /** Where the overview scrolled to by itself. Any other place is one that the member scrolled to. */
  const ownPlace = useRef<number | null>(null)
  const follows = useRef(true)
  const firstShown = shown[0]
  useLayoutEffect(() => {
    const element = scroller.current
    if (!element || width === 0 || !follows.current) return
    const row = rowOf(firstShown, grid)
    const start = EDGE + rowStart(row, grid, pageSizes)
    const height = rowHeight(row, grid, pageSizes)
    const inView = start >= element.scrollTop && start + height <= element.scrollTop + element.clientHeight
    if (ownPlace.current === null || !inView) element.scrollTop = start - (element.clientHeight - height) / 2
    ownPlace.current = element.scrollTop
    // eslint-disable-next-line react-hooks/exhaustive-deps -- only another page or another grid moves the overview.
  }, [firstShown, grid])

  const onScroll = () => {
    const element = scroller.current
    if (element && ownPlace.current !== null && Math.abs(element.scrollTop - ownPlace.current) >= 1) follows.current = false
  }

  const drawn = rows.getVirtualItems()
  const sight = rows.range && { first: rows.range.startIndex, last: rows.range.endIndex }
  const pictures = useSmallPictures(issueId, sight ? pagesInNeed(sight, ROWS_NEAR, grid) : [])

  const onward = sideOfNext({ rightToLeft })
  const onKeyDown = (event: KeyboardEvent) => {
    const steps: Partial<Record<string, number | null>> = {
      ArrowRight: tabbable + onward,
      ArrowLeft: tabbable - onward,
      ArrowDown: pageInRow(tabbable, 1, grid),
      ArrowUp: pageInRow(tabbable, -1, grid),
      Home: 1,
      End: pageCount,
    }
    const next = steps[event.key]
    if (next === undefined) return
    event.preventDefault()
    if (next === null || next < 1 || next > pageCount) return
    flushSync(() => setFocused(next))
    scroller.current?.querySelector<HTMLElement>(`[data-overview-page='${next}']`)?.focus()
  }

  return (
    <Scroller
      ref={scroller}
      tabIndex={-1}
      onScroll={onScroll}
      onKeyDown={onKeyDown}
      onBlur={({ currentTarget, relatedTarget }) => { if (!currentTarget.contains(relatedTarget)) setFocused(null) }}
    >
      <Rows aria-label="Pages" style={{ height: rows.getTotalSize() }}>
        {drawn.flatMap(({ index: row, start, size: height }) => cellsOfRow(row, grid).map((page, index) => {
          if (page === null) return null
          const bookmarked = isBookmarked(page)
          const column = rightToLeft ? grid.columns - 1 - index : index

          return (
            <Cell
              key={page}
              aria-setsize={pageCount}
              aria-posinset={page}
              style={{
                width: grid.cellWidth,
                height,
                transform: `translate(${column * (grid.cellWidth + COLUMN_GAP)}px, ${start}px)`,
              }}
            >
              <Entry
                variant="ghost"
                aria-label={bookmarked ? `Page ${page}, bookmarked` : `Page ${page}`}
                aria-current={shown.includes(page) ? 'page' : undefined}
                data-overview-page={page}
                data-opens-here={page === tabbable || undefined}
                tabIndex={page === tabbable ? 0 : -1}
                onFocus={() => setFocused(page)}
                onClick={({ detail }) => {
                  follows.current = true
                  onChoose(page, detail > 0)
                }}
              >
                <SmallPage
                  pictures={pictures}
                  page={page}
                  size={pictureSize(page, grid, pageSizes)}
                  bookmarked={bookmarked}
                  hasNote={hasNote(page)}
                />
                <Number>{page}</Number>
              </Entry>
            </Cell>
          )
        }))}
      </Rows>
    </Scroller>
  )
}
