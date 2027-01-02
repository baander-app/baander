import { ribbonPlace } from '@/features/reader/lib/geometry'
import type { BookMark, BookPlace } from '../api/types'
import { holds, type Sight } from './reading-state'

/** A page in sight with its bookmarks and the place of its ribbon. */
export interface BookPage {
  start: BookPlace
  isLeft: boolean
  /** Whether it has the character that stays in sight when the pages change: after a jump the one that it led to. */
  isHeld: boolean
  ribbonAt: ReturnType<typeof ribbonPlace>
  bookmarks: readonly BookMark[]
}

export function pagesInSight({ pages, held }: Sight, marks: readonly BookMark[], stageWidth: number): BookPage[] {
  return pages.map(page => {
    // Its outer corner is the left one, also where the last page of a chapter stands beside an empty one.
    const isLeft = page.box.left + page.box.width / 2 < stageWidth / 2 - 1

    return {
      start: page.start,
      isLeft,
      isHeld: holds(page, held),
      ribbonAt: ribbonPlace(page.box, isLeft),
      bookmarks: marks.filter(({ kind, section, start }) => kind === 'bookmark' && holds(page, { section, character: start })),
    }
  })
}
