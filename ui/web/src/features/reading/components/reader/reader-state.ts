import {
  FITTED,
  fittedSize,
  hasRoom,
  moveSheet,
  placeSheet,
  sheetRoom,
  zoomSheet,
  type PageFit,
  type PageView,
  type Point,
  type SheetPlace,
  type SheetRoom,
  type Size,
} from './page-geometry'
import { pageAspect, pageShares, pageSpreads, type PageLayout, type PageSizes } from './page-spreads'
import {
  ARROW_STEP,
  FLICK_SPEED,
  KEY_ZOOM,
  PAGE_STEP,
  SIGN_INSET,
  SIGN_WIDTH,
  TAP_ZOOM,
  TURN_SHARE,
  TWO_PAGES_FROM,
} from './reader-thresholds'

/** A page that a jump left. */
interface LeftPage {
  readonly page: number
  readonly turned: boolean
}

export interface ReaderState {
  readonly pageCount: number
  readonly pageSizes: PageSizes
  readonly stage: Size
  /** The page the reader stands at. The spread that holds it is shown, so the page outlasts a new size of the stage. */
  readonly page: number
  readonly layout: PageLayout
  readonly fit: PageFit
  readonly shifted: boolean
  readonly view: PageView
  /** How far a swipe that may turn the page has gone, in px. */
  readonly swipe: number
  /** Whether the last change moves there, instead of following a hand or jumping. */
  readonly settles: boolean
  readonly forward: boolean
  /** Whether the member turned to the shown page. One that a link or a jump opened is only looked at, and is no place to remember. */
  readonly turned: boolean
  /** The way back through the jumps, with the last one at the end. */
  readonly jumps: readonly LeftPage[]
}

export type ReaderChange = (state: ReaderState) => ReaderState

export interface OpenedIssue {
  pageCount: number
  pageSizes: PageSizes
  page: number | null
  layout?: PageLayout
  fit?: PageFit
}

export function openReader({ pageCount, pageSizes, page, layout = 'fitting', fit = 'page' }: OpenedIssue): ReaderState {
  return {
    pageCount,
    pageSizes,
    stage: { width: 0, height: 0 },
    page: Math.min(pageCount, Math.max(1, page ?? 1)),
    layout,
    fit,
    shifted: false,
    view: FITTED,
    swipe: 0,
    settles: false,
    forward: true,
    turned: false,
    jumps: [],
  }
}

export function showsTwoPages({ layout, stage }: ReaderState): boolean {
  return layout === 'two' || (layout === 'fitting' && stage.width >= TWO_PAGES_FROM)
}

function spreadsOf(state: ReaderState): number[][] {
  return pageSpreads({ ...state, twoPages: showsTwoPages(state) })
}

/** The shown spread, with the one before and the one after it where there is one. */
export function spreadsAround(state: ReaderState): { before?: number[]; shown: number[]; after?: number[] } {
  const spreads = spreadsOf(state)
  const index = spreads.findIndex(spread => spread.includes(state.page))

  return { before: spreads[index - 1], shown: spreads[index], after: spreads[index + 1] }
}

function fittedSpread({ stage, pageSizes, fit }: ReaderState, spread: readonly number[]): Size {
  const aspect = spread.reduce((sum, page) => sum + pageAspect(pageSizes, page), 0)

  return fittedSize(stage, aspect, fit)
}

function shownSize(state: ReaderState): Size {
  return fittedSpread(state, spreadsAround(state).shown)
}

/** Where a spread stands. The one before shows its right edge and the one after its left, where a swipe goes on. */
export function placeSpread(state: ReaderState, spread: readonly number[], side: -1 | 0 | 1): SheetPlace {
  const view = side === 0 ? state.view : { ...state.view, across: side < 0 ? 1 : 0, down: 0 }

  return placeSheet(state.stage, fittedSpread(state, spread), view)
}

/**
 * Where the sign of a bookmark stands on the stage: in the upper outer corner of what can be seen of
 * the page, or nowhere when that is too narrow for it.
 */
export function placeSign(state: ReaderState, spread: readonly number[], side: -1 | 0 | 1, page: number): Point | null {
  const sheet = placeSpread(state, spread, side)
  const shares = pageShares(state.pageSizes, spread)
  const index = spread.indexOf(page)
  const start = sheet.left + sheet.width * shares.slice(0, index).reduce((sum, share) => sum + share, 0)
  const left = Math.max(0, start)
  const right = Math.min(state.stage.width, start + sheet.width * shares[index])
  if (right - left < SIGN_WIDTH + 2 * SIGN_INSET) return null
  const isLeftPage = index === 0 && spread.length > 1

  return { x: isLeftPage ? left + SIGN_INSET : right - SIGN_INSET - SIGN_WIDTH, y: Math.max(0, sheet.top) }
}

export function roomToMove(state: ReaderState): SheetRoom {
  return sheetRoom(state.stage, shownSize(state), state.view)
}

export function canMove(state: ReaderState): boolean {
  return hasRoom(roomToMove(state))
}

/** The page to remember: the first one shown, or the last page of the issue as soon as it is in view. */
export function readPage(state: ReaderState): number {
  const { shown } = spreadsAround(state)

  return shown.includes(state.pageCount) ? state.pageCount : shown[0]
}

type Landing = Omit<PageView, 'zoom'>

const AT_START: Landing = { across: 0, down: 0 }
const AT_RIGHT_EDGE: Landing = { across: 1, down: 0 }
const AT_END: Landing = { across: 1, down: 1 }

export function resizeStage(stage: Size): ReaderChange {
  return state => (
    stage.width === state.stage.width && stage.height === state.stage.height ? state : { ...state, stage, settles: false }
  )
}

/** Turns to the spread before or after. At the ends of the issue nothing turns. The zoom stays. */
export function turnPage(step: 1 | -1, landing = AT_START): ReaderChange {
  return state => {
    const { before, after } = spreadsAround(state)
    const next = step > 0 ? after : before
    if (!next) return { ...state, swipe: 0, settles: true }

    return {
      ...state,
      page: next[0],
      view: { ...state.view, ...landing },
      swipe: 0,
      settles: true,
      forward: step > 0,
      turned: true,
    }
  }
}

/** Shows `page` without movement. Of two pages that are larger than the stage, the wanted one comes into view. */
function openAt(state: ReaderState, page: number): ReaderState {
  const moved = { ...state, page, swipe: 0, settles: false, forward: page > state.page }
  const isRightPage = spreadsAround(moved).shown.indexOf(page) > 0

  return { ...moved, view: { ...state.view, ...(isRightPage ? AT_RIGHT_EDGE : AT_START) } }
}

/** Jumps to a page, and remembers the one before when it goes out of sight. */
export function goToPage(wanted: number): ReaderChange {
  return state => {
    const page = Math.min(state.pageCount, Math.max(1, wanted))
    if (page === state.page) return state
    if (spreadsAround(state).shown.includes(page)) return openAt(state, page)

    return {
      ...openAt(state, page),
      turned: false,
      jumps: [...state.jumps, { page: state.page, turned: state.turned }],
    }
  }
}

/** The page that the way back leads to, or null when no jump is left. */
export function returnPage({ jumps }: ReaderState): number | null {
  return jumps.at(-1)?.page ?? null
}

/** Goes back to the page before the last jump. A place that was reported since then gives way to that page. */
export function goBack(): ReaderChange {
  return state => {
    const left = state.jumps.at(-1)
    if (!left) return state

    return {
      ...openAt(state, left.page),
      turned: state.turned || left.turned,
      jumps: state.jumps.slice(0, -1),
    }
  }
}

export function chooseFit(fit: PageFit): ReaderChange {
  return state => ({ ...state, fit, view: FITTED, settles: true })
}

export function chooseLayout(layout: PageLayout): ReaderChange {
  return state => ({ ...state, layout, settles: false })
}

export function shiftPairs(): ReaderChange {
  return state => ({ ...state, shifted: !state.shifted, settles: false })
}

/** Follows two fingers, or the wheel: `start` is the view that `zoom` and `from` were measured in. */
export function zoomTo(zoom: number, from: Point, to: Point, start?: PageView): ReaderChange {
  return state => ({
    ...state,
    view: zoomSheet(state.stage, shownSize(state), start ?? state.view, zoom, from, to),
    swipe: 0,
    settles: false,
  })
}

export function zoomBy(factor: number, at: Point): ReaderChange {
  return state => zoomTo(state.view.zoom * factor, at, at)(state)
}

/** A double tap: into the page at the point, and back to the page that fits. */
export function zoomInOrOut(at: Point): ReaderChange {
  return state => ({
    ...zoomTo(state.view.zoom > 1 ? 1 : TAP_ZOOM, at, at)(state),
    settles: true,
  })
}

/** A page that cannot move leaves the state as it is, so nothing is drawn again. */
export function movePage(by: Point): ReaderChange {
  return state => {
    const view = moveSheet(state.stage, shownSize(state), state.view, by)
    const moved = view.across !== state.view.across || view.down !== state.view.down

    return moved ? { ...state, view, settles: false } : state
  }
}

/** Follows a finger that may turn the page. Past the ends of the issue the page stays where it is. */
export function swipePage(by: number): ReaderChange {
  return state => {
    const { before, after } = spreadsAround(state)
    const open = by < 0 ? after : before

    const swipe = open ? by : 0

    return swipe === state.swipe ? state : { ...state, swipe, settles: false }
  }
}

/** Ends a swipe at `speed` px per ms. A quick one turns the way it goes, a slow one after its share of the width. */
export function releaseSwipe(speed: number): ReaderChange {
  return state => {
    const { swipe, stage } = state
    const turns = Math.abs(speed) > FLICK_SPEED
      ? Math.sign(speed) === Math.sign(swipe)
      : Math.abs(swipe) > stage.width * TURN_SHARE
    if (swipe === 0 || !turns) return { ...state, swipe: 0, settles: true }

    return swipe < 0 ? turnPage(1)(state) : turnPage(-1, AT_RIGHT_EDGE)(state)
  }
}

export const READER_KEYS = [
  'ArrowRight', 'ArrowLeft', 'ArrowDown', 'ArrowUp',
  'PageDown', 'PageUp', ' ', 'Home', 'End', '+', '=', '-', '0',
] as const

export type ReaderKey = (typeof READER_KEYS)[number]

/** Moves within a page that is larger than the stage first, and turns at its edge. */
export function pressKey(key: ReaderKey): ReaderChange {
  return state => {
    const { width, height } = state.stage
    const room = roomToMove(state)
    const middle = { x: width / 2, y: height / 2 }
    const move = (x: number, y: number): ReaderState => ({ ...movePage({ x, y })(state), settles: true })
    const nextColumn = (x: number, down: number): ReaderState => {
      const moved = move(x, 0)

      return { ...moved, view: { ...moved.view, down } }
    }

    switch (key) {
      case 'ArrowRight':
        return room.right ? move(-width * ARROW_STEP, 0) : turnPage(1)(state)
      case 'ArrowLeft':
        return room.left ? move(width * ARROW_STEP, 0) : turnPage(-1, AT_RIGHT_EDGE)(state)
      case 'ArrowDown':
        return room.down ? move(0, -height * ARROW_STEP) : turnPage(1)(state)
      case 'ArrowUp':
        return room.up ? move(0, height * ARROW_STEP) : turnPage(-1, AT_END)(state)
      case 'PageDown':
      case ' ':
        if (room.down) return move(0, -height * PAGE_STEP)
        return room.right ? nextColumn(-width * PAGE_STEP, 0) : turnPage(1)(state)
      case 'PageUp':
        if (room.up) return move(0, height * PAGE_STEP)
        return room.left ? nextColumn(width * PAGE_STEP, 1) : turnPage(-1, AT_END)(state)
      case 'Home':
        return goToPage(1)(state)
      case 'End':
        return goToPage(state.pageCount)(state)
      case '+':
      case '=':
        return { ...zoomBy(KEY_ZOOM, middle)(state), settles: true }
      case '-':
        return { ...zoomBy(1 / KEY_ZOOM, middle)(state), settles: true }
      case '0':
        return { ...state, view: FITTED, settles: true }
    }
  }
}
