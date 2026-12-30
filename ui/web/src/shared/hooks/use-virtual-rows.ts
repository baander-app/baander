import { useCallback, useRef, useState, type KeyboardEvent } from 'react'
import { flushSync } from 'react-dom'
import { defaultRangeExtractor, useVirtualizer, type Range } from '@tanstack/react-virtual'

/** Rows drawn above and below those in sight. */
const OVERSCAN = 6

/** What makes a control the one that the arrow keys lead to in its row. */
export interface RowControl {
  'data-row': number
  tabIndex: 0 | -1
  onFocus: () => void
}

interface VirtualRowsOptions {
  count: number
  rowHeight: number
  /** The row that the list opens at. */
  initialRow?: number
}

/**
 * Draws the rows of a long list that are in sight. One row at a time is in the tab order, and the
 * arrow keys, Home and End lead to the others; it is drawn wherever the list was scrolled to, so that
 * the Tab key always finds it.
 */
export function useVirtualRows({ count, rowHeight, initialRow = 0 }: VirtualRowsOptions) {
  const scroller = useRef<HTMLDivElement>(null)
  const [chosen, setChosen] = useState(initialRow)
  const tabbable = Math.min(chosen, count - 1)
  const rangeExtractor = useCallback((range: Range) => (
    [...new Set([...defaultRangeExtractor(range), tabbable])]
      .filter(row => row >= 0)
      .sort((one, other) => one - other)
  ), [tabbable])
  const rows = useVirtualizer({
    count,
    getScrollElement: () => scroller.current,
    estimateSize: () => rowHeight,
    initialOffset: Math.max(0, (initialRow - 2) * rowHeight),
    overscan: OVERSCAN,
    rangeExtractor,
  })

  function onKeyDown(event: KeyboardEvent) {
    const steps: Partial<Record<string, number>> = {
      ArrowDown: tabbable + 1,
      ArrowUp: tabbable - 1,
      Home: 0,
      End: count - 1,
    }
    const next = steps[event.key]
    if (next === undefined || next < 0 || next >= count) return
    event.preventDefault()
    flushSync(() => setChosen(next))
    scroller.current?.querySelector<HTMLElement>(`[data-row='${next}']`)?.focus()
  }

  return {
    scroller,
    onKeyDown,
    height: rows.getTotalSize(),
    rows: rows.getVirtualItems(),
    rowControl: (row: number): RowControl => ({
      'data-row': row,
      tabIndex: row === tabbable ? 0 : -1,
      onFocus: () => setChosen(row),
    }),
  }
}
