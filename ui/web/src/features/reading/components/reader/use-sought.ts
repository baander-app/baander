import { useEffect, useRef } from 'react'
import type { Highlight } from '../../api/types'
import type { PageWords } from '../../services/use-reader-queries'
import { columnUnder } from './column-under'
import { bringIntoSight, showFind, spreadsAround, type ReaderChange, type ReaderState } from './reader-state'
import type { Find } from './word-selection'

/** The place that a search result or a mark asks for. */
export interface AskedPlace {
  page: number
  /** The highlight there, or null for a page and what the search found on it. */
  markId: string | null
}

interface SoughtOptions {
  state: ReaderState
  change: (change: ReaderChange) => void
  words: ReadonlyMap<number, PageWords>
  finds: ReadonlyMap<number, readonly Find[]>
  /** Whether the pages are looked at, and not read as text. */
  arePagesRead: boolean
  highlights: readonly Highlight[]
}

/**
 * Brings what a result or a list led to into sight, on a page that is larger than the window: the first
 * find or the highlight. A find whose lines are too low to be read has its column enlarged. The words come
 * after the page, so a member who has moved it by then is left alone.
 *
 * @returns seeks another place, and is called before its page is opened
 */
export function useSought(
  asked: AskedPlace | null,
  { state, change, words, finds, arePagesRead, highlights }: SoughtOptions,
) {
  const sought = useRef<(AskedPlace & { seenAt: string | null }) | null>(asked && { ...asked, seenAt: null })

  useEffect(() => {
    const place = sought.current
    if (!place || state.stage.width === 0 || !spreadsAround(state).shown.includes(place.page)) return
    const { view, scroll: { top, left } } = state
    const now = [view.zoom, view.across, view.down, top, left].join()
    place.seenAt ??= now
    const isUntouched = place.seenAt === now
    const lines = place.markId === null
      ? finds.get(place.page)?.[0]?.boxes
      : highlights.find(({ publicId }) => publicId === place.markId)?.lines
    if (isUntouched && !lines) return
    sought.current = null
    if (!isUntouched || !lines) return
    const [line] = lines
    const text = place.markId === null && arePagesRead ? words.get(place.page)?.text : null
    const column = text && columnUnder(text, { x: (line[0] + line[2]) / 2, y: (line[1] + line[3]) / 2 })
    change(column ? showFind(place.page, line, column) : bringIntoSight(place.page, line))
  })

  return (place: AskedPlace) => { sought.current = { ...place, seenAt: null } }
}
