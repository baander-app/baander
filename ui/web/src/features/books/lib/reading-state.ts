import type { BookEventOf } from '../../../../../book-view/src/index.ts'
import type { BookPlace } from '../api/types'

export type Sight = Omit<BookEventOf<'place'>, 'type'>

/** What is reported of a place: the first character in sight, and where the sight ends. */
export type StoodAt = BookPlace & { end: BookPlace }

export interface ReadingState {
  /** Null until the first pages are there. */
  sight: Sight | null
  /** How often other pages came into sight by a turn or a jump. */
  moves: number
  /** Where the jumps began, the last one at the end. */
  jumps: readonly BookPlace[]
  /** Whether the pages that come next are those before a jump, which is none itself. */
  isReturning: boolean
  /** Whether the member has read on from where the book opened. */
  hasTurned: boolean
  /** Null until there is something to report. */
  stoodAt: StoodAt | null
}

export type ReadingAction =
  /** @param opensWhereRead whether the book opened where the member stopped, and not at a place that was asked for */
  | { type: 'see'; sight: Sight; opensWhereRead: boolean }
  | { type: 'goBack' }

export const NOTHING_SEEN: ReadingState = {
  sight: null,
  moves: 0,
  jumps: [],
  isReturning: false,
  hasTurned: false,
  stoodAt: null,
}

export function isSamePlace(one: BookPlace, other: BookPlace): boolean {
  return one.section === other.section && one.character === other.character
}

function isBehind(one: BookPlace, other: BookPlace): boolean {
  return one.section > other.section || (one.section === other.section && one.character > other.character)
}

/** Whether a place lies on a page. An empty page holds the place that it begins with. */
export function holds({ start, end }: { start: BookPlace; end: BookPlace }, place: BookPlace): boolean {
  return isSamePlace(start, place) || (isBehind(place, start) && isBehind(end, place))
}

/**
 * What follows from the pages that are in sight now. Only a turn and a scroll tell where somebody reads: a look
 * at the last page is no reason to call the book read, except when the book opens there and has nowhere to turn.
 */
export function readingState(state: ReadingState, action: ReadingAction): ReadingState {
  if (action.type === 'goBack') return { ...state, jumps: state.jumps.slice(0, -1), isReturning: true }

  const { sight, opensWhereRead } = action
  const { by, start, end, share } = sight
  // Another layout shows the same words, and can come while a jump is on its way.
  if (by === 'layout') return { ...state, sight }
  const hasRead = by === 'turn' || by === 'scroll'
  const isJump = by === 'jump' && !state.isReturning && state.sight !== null && !isSamePlace(state.sight.start, start)
  const isWhole = by === 'open' && opensWhereRead && share.end === 1

  return {
    sight,
    moves: by === 'scroll' ? state.moves : state.moves + 1,
    jumps: isJump ? [...state.jumps, state.sight!.start] : state.jumps,
    isReturning: false,
    hasTurned: state.hasTurned || hasRead,
    stoodAt: hasRead || isWhole ? { ...start, end } : state.stoodAt,
  }
}
