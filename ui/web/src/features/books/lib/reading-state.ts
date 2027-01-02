import { FORGETS_JUMPS_AFTER } from '@/features/reader/lib/thresholds'
import type { BookEventOf } from '../../../../../book-view/src/index.ts'
import type { BookPlace } from '../api/types'
import { percent } from './book-state'

export type Sight = Omit<BookEventOf<'place'>, 'type'>

/** Whether the engine has only laid the pages out again, as for a picture of another page, and nothing in sight has moved. */
export function isSameView(now: Sight, before: Sight | null): boolean {
  return now.by === 'layout' && before !== null && JSON.stringify(now.pages) === JSON.stringify(before.pages)
}

/** What is reported of a place: the first character in sight, and where the sight ends. */
export type StoodAt = BookPlace & { end: BookPlace }

/** What was in sight where a jump began, and whether somebody had only looked at it, as after a jump before. */
export type LeftPlace = Sight & { isLook: boolean }

export interface ReadingState {
  /** Null until the first pages are there. */
  sight: Sight | null
  /** How often other pages came into sight by a turn or a jump. */
  moves: number
  /** What was in sight where the jumps began, the last one at the end. */
  jumps: readonly LeftPlace[]
  /** How many turns somebody has read on since the last jump, or heights of the window where the pages scroll. */
  turnsSinceJump: number
  /** What was in sight when the last of these heights was counted. */
  countedAt: Sight | null
  /**
   * While somebody steps through the finds of a search: whether that has left a way back yet, and whether the pages that
   * come next are those of a step. All steps together are one jump.
   */
  findRun: { hasWayBack: boolean; isOnItsWay: boolean } | null
  /** The place before a jump, when the pages that come next are those. That is no jump itself. */
  returnsTo: LeftPlace | null
  /** Whether a jump or an address led to the pages in sight, and nobody has stayed or read on there yet. */
  isLooking: boolean
  /** Whether the member has read on from where the book opened. */
  hasTurned: boolean
  /** Null until there is something to report. */
  stoodAt: StoodAt | null
}

export type ReadingAction =
  /** @param opensWhereRead whether the book opened where the member stopped, and not at a place that was asked for */
  | { type: 'see'; sight: Sight; opensWhereRead: boolean }
  | { type: 'goBack' }
  /** A step to a find begins. */
  | { type: 'goToFind' }
  /** Other words are sought, or none any more. */
  | { type: 'endFinds' }
  /** Somebody has looked at the pages in sight for a while. */
  | { type: 'stay' }

export const NOTHING_SEEN: ReadingState = {
  sight: null,
  moves: 0,
  jumps: [],
  turnsSinceJump: 0,
  countedAt: null,
  findRun: null,
  returnsTo: null,
  isLooking: false,
  hasTurned: false,
  stoodAt: null,
}

export function isSamePlace(one: BookPlace, other: BookPlace): boolean {
  return one.section === other.section && one.character === other.character
}

function standing({ start, end }: Sight): StoodAt {
  return { ...start, end }
}

export function isBehind(one: BookPlace, other: BookPlace): boolean {
  return one.section > other.section || (one.section === other.section && one.character > other.character)
}

/** Whether a place lies on a page. An empty page holds the place that it begins with. */
export function holds({ start, end }: { start: BookPlace; end: BookPlace }, place: BookPlace): boolean {
  return isSamePlace(start, place) || (isBehind(place, start) && isBehind(end, place))
}

/** Whether the first pages were in sight, or ones so near to them that their share names no other place. */
export function isBeginning({ share }: Pick<Sight, 'share'>): boolean {
  return share.start === 0 || percent(share.end) === percent(0)
}

/** Whether nothing of what was in sight is left. */
function hasLeft(sight: Sight, before: Sight | null): boolean {
  return before !== null && (!isBehind(before.end, sight.start) || !isBehind(sight.end, before.start))
}

/**
 * What follows from the pages that are in sight now. A turn, a scroll and a longer stay tell where somebody reads,
 * and so does the way back to where they read before, but not to what they had only looked at. A look at the last page is no reason to call the book read,
 * except when the book opens there and has nowhere to turn.
 */
export function readingState(state: ReadingState, action: ReadingAction): ReadingState {
  if (action.type === 'goBack') {
    return { ...state, jumps: state.jumps.slice(0, -1), turnsSinceJump: 0, findRun: null, returnsTo: state.jumps.at(-1) ?? null }
  }
  if (action.type === 'goToFind') {
    return { ...state, findRun: { hasWayBack: state.findRun?.hasWayBack ?? false, isOnItsWay: true } }
  }
  if (action.type === 'endFinds') return { ...state, findRun: null }
  if (action.type === 'stay') {
    if (!state.sight) return state

    return { ...state, isLooking: false, hasTurned: true, stoodAt: standing(state.sight) }
  }

  const { sight, opensWhereRead } = action
  const { by, start, share } = sight
  // Another layout shows the same words, and can come while a jump is on its way.
  if (by === 'layout') return { ...state, sight }
  const hasRead = by === 'turn' || by === 'scroll'
  const run = state.findRun?.isOnItsWay ? state.findRun : null
  const hasMoved = by === 'jump' && !state.returnsTo && state.sight !== null && !isSamePlace(state.sight.start, start)
  const isJump = hasMoved && !run?.hasWayBack
  const isWhole = by === 'open' && opensWhereRead && share.end === 1
  const back = by === 'jump' ? state.returnsTo : null
  const isTurn = by === 'turn' || (by === 'scroll' && hasLeft(sight, state.countedAt))
  const turnsSinceJump = isJump ? 0 : state.turnsSinceJump + (isTurn ? 1 : 0)
  const jumpsKept = turnsSinceJump < FORGETS_JUMPS_AFTER ? state.jumps : []
  // Each find is a look of its own, also those that share one way back.
  const isLooking = hasMoved || (by === 'open' && !opensWhereRead) || (back ? back.isLook : state.isLooking && !hasRead)

  return {
    sight,
    moves: by === 'scroll' ? state.moves : state.moves + 1,
    jumps: isJump ? [...jumpsKept, { ...state.sight!, isLook: state.isLooking }] : jumpsKept,
    turnsSinceJump,
    countedAt: by === 'scroll' && !isTurn ? state.countedAt : sight,
    findRun: run
      ? { hasWayBack: run.hasWayBack || isJump, isOnItsWay: false }
      : by === 'scroll' && !isTurn ? state.findRun : null,
    returnsTo: null,
    isLooking,
    hasTurned: state.hasTurned || hasRead,
    stoodAt: hasRead || isWhole || (back && !back.isLook && state.stoodAt) ? standing(sight) : state.stoodAt,
  }
}
