import { useEffect, useRef } from 'react'
import type { Highlight } from '../../api/types'
import type { PageView } from './page-geometry'
import { bringIntoSight, spreadsAround, type ReaderChange, type ReaderState } from './reader-state'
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
  finds: ReadonlyMap<number, readonly Find[]>
  highlights: readonly Highlight[]
}

/**
 * Brings what a result or a list led to into sight, on a page that is larger than the window: the first
 * find or the highlight. The words come after the page, so a member who has moved it by then is left alone.
 *
 * @returns seeks another place, and is called before its page is opened
 */
export function useSought(asked: AskedPlace | null, { state, change, finds, highlights }: SoughtOptions) {
  const sought = useRef<(AskedPlace & { view: PageView | null }) | null>(asked && { ...asked, view: null })

  useEffect(() => {
    const place = sought.current
    if (!place || state.stage.width === 0 || !spreadsAround(state).shown.includes(place.page)) return
    place.view ??= state.view
    const isUntouched = place.view === state.view
    const lines = place.markId === null
      ? finds.get(place.page)?.[0]?.boxes
      : highlights.find(({ publicId }) => publicId === place.markId)?.lines
    if (isUntouched && !lines) return
    sought.current = null
    if (isUntouched && lines) change(bringIntoSight(place.page, lines[0]))
  })

  return (place: AskedPlace) => { sought.current = { ...place, view: null } }
}
