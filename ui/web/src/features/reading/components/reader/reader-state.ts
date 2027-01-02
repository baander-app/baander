import { ribbonPlace, type Area, type Point, type Size } from '@/features/reader/lib/geometry'
import type { PageLayout } from '@/features/reader/lib/page-layouts'
import { FORGETS_JUMPS_AFTER, SIGHT_EDGE, SIGN_INSET, SIGN_WIDTH, WIDE_READER } from '@/features/reader/lib/thresholds'
import { edgeWidth } from '../../../../../../book-view/src/index.ts'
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
  type SheetRoom,
} from './page-geometry'
import { pageAspect, pageShares, pageSpreads, type PageSizes } from './page-spreads'
import { heightInStrip, pageAtHeight, pageStrip, STRIP_GAP, type PageStrip } from './page-strip'
import type { Column } from './column-under'
import {
  ARROW_STEP,
  COLUMN_SHARE,
  FLICK_SPEED,
  KEY_ZOOM,
  LEAST_LINE,
  MAX_ZOOM,
  PAGE_STEP,
  TAP_ZOOM,
  TURN_SHARE,
  WORTH_FITTING,
} from './reader-thresholds'
import type { Box } from './word-selection'

/** A page that a jump left, with the part of it that was in sight. */
interface LeftPage extends Pick<ReaderState, 'stage' | 'layout' | 'view' | 'scroll'> {
  readonly page: number
  readonly turned: boolean
  /** Whether it was only looked at, as after a jump before it. */
  readonly isLook: boolean
}

export interface ReaderState {
  readonly pageCount: number
  readonly pageSizes: PageSizes
  /** Whether the title is read from right to left. Pages, spreads and their names keep the order of reading. */
  readonly rightToLeft: boolean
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
  /** Whether a link, a jump or a find led to the shown page, and nobody has stayed or read on there yet. */
  readonly isLook: boolean
  /** The way back through the jumps, with the last one at the end. */
  readonly jumps: readonly LeftPage[]
  readonly turnsSinceJump: number
  /** While somebody steps through the finds of a search: whether that has left a way back yet. All steps together are one jump. */
  readonly findRun: { readonly hasWayBack: boolean } | null
  readonly scroll: ScrollPlace
}

/** What the stage shows of pages that follow each other without a turn. */
export interface ScrollPlace {
  readonly top: number
  readonly left: number
  /** Whether the reader went there, and the stage has to follow. Otherwise a hand has moved the stage. */
  readonly isOrdered: boolean
  /** Where the last height of the stage was counted that somebody has read on. */
  readonly countedAt: number
}

export type ReaderChange = (state: ReaderState) => ReaderState

export interface OpenedIssue {
  pageCount: number
  pageSizes: PageSizes
  page: number | null
  layout?: PageLayout
  fit?: PageFit
  rightToLeft?: boolean
  /** Whether a link asked for the page, which is no place to remember yet. */
  isLook?: boolean
}

export function openReader({
  pageCount,
  pageSizes,
  page,
  layout = 'fitting',
  fit = 'page',
  rightToLeft = false,
  isLook = false,
}: OpenedIssue): ReaderState {
  const state: ReaderState = {
    pageCount,
    pageSizes,
    rightToLeft,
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
    isLook,
    jumps: [],
    turnsSinceJump: 0,
    findRun: null,
    scroll: { top: 0, left: 0, isOrdered: true, countedAt: 0 },
  }

  return { ...state, view: seen(state, FITTED) }
}

/** A side of the shown pages: -1 is the left one and 1 the right one. */
export type Side = -1 | 1

/** The side from which the next page comes in. */
export function sideOfNext({ rightToLeft }: Pick<ReaderState, 'rightToLeft'>): Side {
  return rightToLeft ? -1 : 1
}

/** Turns a share of the width that is measured along the reading direction into one from the left, and back. */
function fromLeft({ rightToLeft }: ReaderState, share: number): number {
  return rightToLeft ? 1 - share : share
}

export function showsTwoPages({ layout, stage }: ReaderState): boolean {
  return layout === 'two' || (layout === 'fitting' && stage.width >= WIDE_READER)
}

/** Whether the pages follow each other without a turn. */
export function isScrolled({ layout }: Pick<ReaderState, 'layout'>): boolean {
  return layout === 'scroll'
}

function stripOf({ pageSizes, pageCount, stage, view }: ReaderState): PageStrip {
  return pageStrip(pageSizes, pageCount, stage.width, view.zoom)
}

export const stripHeight = (state: ReaderState): number => stripOf(state).height

/** How far the stage can go at most. */
function scrollRoom(state: ReaderState): Point {
  const strip = stripOf(state)

  return { x: Math.max(0, strip.width - state.stage.width), y: Math.max(0, strip.height - state.stage.height) }
}

/** The stage at another place of the strip, as far as that goes. The page in its middle is the shown one. */
function scrolledTo(state: ReaderState, { x, y }: Point, page?: number): ReaderState {
  const room = scrollRoom(state)
  const [top, left] = [Math.min(room.y, Math.max(0, y)), Math.min(room.x, Math.max(0, x))]

  return {
    ...state,
    page: page ?? pageAtHeight(stripOf(state), top + state.stage.height / 2),
    forward: top === state.scroll.top ? state.forward : top > state.scroll.top,
    scroll: { top, left, isOrdered: true, countedAt: top },
  }
}

/** The page in the middle of the stage, with the one above and the one below it as far as they are in sight. */
function pagesInSight(state: ReaderState): number[] {
  const { scroll: { top }, stage: { height }, page } = state
  const strip = stripOf(state)
  const first = Math.max(page - 1, pageAtHeight(strip, top + STRIP_GAP))
  const last = Math.min(page + 1, pageAtHeight(strip, top + height))

  return [page - 1, page, page + 1].filter(other => other === page || (other >= first && other <= last))
}

/** Whether the last page is wholly in sight, or its end where it is higher than the stage. */
export function isAtEnd(state: ReaderState): boolean {
  if (!isScrolled(state)) return spreadsAround(state).shown.includes(state.pageCount)

  return state.stage.height > 0 && state.scroll.top >= scrollRoom(state).y - 1
}

/** The spreads of the open issue. A finger that moves asks for them many times, and they change with a choice alone. */
const known = new WeakMap<PageSizes, { layout: string; spreads: number[][] }>()

export function spreadsOf(state: ReaderState): number[][] {
  const twoPages = showsTwoPages(state)
  const layout = `${state.pageCount} ${twoPages} ${state.shifted}`
  const last = known.get(state.pageSizes)
  if (last?.layout === layout) return last.spreads
  const spreads = pageSpreads({ ...state, twoPages })
  known.set(state.pageSizes, { layout, spreads })

  return spreads
}

/** The shown spread, with the one before and the one after it where there is one. */
export function spreadsAround(state: ReaderState): { before?: number[]; shown: number[]; after?: number[] } {
  if (isScrolled(state)) {
    if (state.stage.height === 0) return { shown: [state.page] }

    return {
      before: state.scroll.top > 0 ? [Math.max(1, state.page - 1)] : undefined,
      shown: pagesInSight(state),
      after: isAtEnd(state) ? undefined : [Math.min(state.pageCount, state.page + 1)],
    }
  }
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

/**
 * `view` as the shown sheet takes it. One that has no room sideways stands at the edge where reading
 * begins, so that this edge is in sight once a pair or a narrower stage gives it room.
 */
function seen(state: ReaderState, view: PageView): PageView {
  if (isScrolled(state)) return view

  return shownSize(state).width * view.zoom <= state.stage.width ? { ...view, across: fromLeft(state, 0) } : view
}

/**
 * Where a spread stands: the shown one, or with `step` the one before or after it. These two show the
 * edge next to the shown one, where a swipe goes on.
 */
export function placeSpread(state: ReaderState, spread: readonly number[], step: -1 | 0 | 1): Area {
  const view = step === 0 ? state.view : { ...state.view, across: fromLeft(state, step < 0 ? 1 : 0), down: 0 }

  return placeSheet(state.stage, fittedSpread(state, spread), view)
}

/** Where a page of a spread stands on the stage. */
export function placePage(state: ReaderState, spread: readonly number[], step: -1 | 0 | 1, page: number): Area {
  if (isScrolled(state)) {
    const strip = stripOf(state)
    const { width, tops } = strip
    const beside = (state.stage.width - width) / 2

    return {
      left: beside > 0 ? beside : -state.scroll.left,
      top: tops[page - 1] - state.scroll.top,
      width,
      height: heightInStrip(strip, page),
    }
  }
  const sheet = placeSpread(state, spread, step)
  const shares = pageShares(state.pageSizes, spread)
  const index = spread.indexOf(page)
  const atItsLeft = state.rightToLeft ? shares.slice(index + 1) : shares.slice(0, index)

  return {
    ...sheet,
    left: sheet.left + sheet.width * atItsLeft.reduce((sum, share) => sum + share, 0),
    width: sheet.width * shares[index],
  }
}

/** The full width and height of a page in the units of the boxes on it. */
const WHOLE_PAGE = 10_000

/** A point of the stage in the units of the boxes on `page`, also when it lies beside the page. */
export function pointOnPage(state: ReaderState, page: number, { x, y }: Point): Point {
  const place = placePage(state, spreadsAround(state).shown, 0, page)

  return { x: (x - place.left) / place.width * WHOLE_PAGE, y: (y - place.top) / place.height * WHOLE_PAGE }
}

/** A length in px in the units of the boxes on `page`, across and down. */
export function lengthOnPage(state: ReaderState, page: number, length: number): Point {
  const { width, height } = placePage(state, spreadsAround(state).shown, 0, page)

  return { x: length / width * WHOLE_PAGE, y: length / height * WHOLE_PAGE }
}

/** The shown page at a point of the stage, or null beside the pages. */
export function pageAt(state: ReaderState, point: Point): number | null {
  return spreadsAround(state).shown.find(page => {
    const { x, y } = pointOnPage(state, page, point)

    return x >= 0 && x < WHOLE_PAGE && y >= 0 && y < WHOLE_PAGE
  }) ?? null
}

/** Where a box on a shown page lies on the stage. */
export function placeBox(state: ReaderState, page: number, [left, top, right, bottom]: Box): Area {
  const place = placePage(state, spreadsAround(state).shown, 0, page)

  return {
    left: place.left + place.width * left / WHOLE_PAGE,
    top: place.top + place.height * top / WHOLE_PAGE,
    width: place.width * (right - left) / WHOLE_PAGE,
    height: place.height * (bottom - top) / WHOLE_PAGE,
  }
}

/** The part of a shown page that the stage has in sight, in the units of the boxes on it. */
export function sightOf(state: ReaderState, page: number): Box {
  const { width, height } = state.stage
  const start = pointOnPage(state, page, { x: 0, y: 0 })
  const end = pointOnPage(state, page, { x: width, y: height })

  return [Math.max(0, start.x), Math.max(0, start.y), Math.min(WHOLE_PAGE, end.x), Math.min(WHOLE_PAGE, end.y)]
}

/** Moves a page that is larger than the stage so far that a box on it is in sight, clear of the bars. */
export function bringIntoSight(page: number, box: Box): ReaderChange {
  return state => {
    if (!spreadsAround(state).shown.includes(page)) return state
    const { left, top, width, height } = placeBox(state, page, box)
    /** How far to move, so that the start of what is too long for the stage is in sight. */
    const missing = (start: number, length: number, stage: number, edge: number) => {
      if (start < edge) return edge - start

      return Math.max(edge - start, Math.min(0, stage - edge - start - length))
    }
    const by = {
      x: missing(left, width, state.stage.width, SIGHT_EDGE),
      y: missing(top, height, state.stage.height, SIGHT_EDGE),
    }
    // Less than a pixel is what the shares of a page are rounded by.
    const moved = Math.hypot(by.x, by.y) < 1 ? state : movePage(by)(state)

    return moved === state ? state : { ...moved, settles: true }
  }
}

/** Whether the ribbon of a page hangs at its left corner, which is the outer one of the left page of two. */
export function hangsAtLeft(state: ReaderState, spread: readonly number[], page: number): boolean {
  return !isScrolled(state) && spread.length === 2 && page === (state.rightToLeft ? spread[1] : spread[0])
}

/**
 * Where the sign of a bookmark stands on the stage: in the upper outer corner of what can be seen of
 * the page, or nowhere when that is too narrow for it.
 */
export function placeSign(state: ReaderState, spread: readonly number[], step: -1 | 0 | 1, page: number): Point | null {
  const place = placePage(state, spread, step, page)
  const left = Math.max(0, place.left)
  const right = Math.min(state.stage.width, place.left + place.width)
  if (right - left < SIGN_WIDTH + 2 * SIGN_INSET) return null

  return ribbonPlace({ ...place, left, width: right - left }, hangsAtLeft(state, spread, page))
}

export function roomToMove(state: ReaderState): SheetRoom {
  if (isScrolled(state)) {
    const { scroll: { top, left } } = state
    const room = scrollRoom(state)

    return { left: left > 0, right: left < room.x, up: top > 0, down: top < room.y }
  }

  return sheetRoom(state.stage, shownSize(state), state.view)
}

export function canMove(state: ReaderState): boolean {
  return hasRoom(roomToMove(state))
}

/** The side that a tap at the edge leads to, by a move of the page or a turn, or null in the middle and where nothing follows. */
export function sideOfTap(state: ReaderState, { x }: Point): Side | null {
  if (isScrolled(state)) return null
  const { width } = state.stage
  const edge = edgeWidth(width, showsTwoPages(state) ? 2 : 1)
  if (x >= edge && x <= width - edge) return null
  const side = x < edge ? -1 : 1
  const room = roomToMove(state)
  const { before, after } = spreadsAround(state)
  const hasMore = side > 0 ? room.right : room.left

  return hasMore || (side === sideOfNext(state) ? after : before) ? side : null
}

/** The page to remember: the first one shown, or the last page of the issue as soon as it is in view. */
export function readPage(state: ReaderState): number {
  // The last page counts once its end was in sight, since it would call the issue read.
  if (isScrolled(state)) return isAtEnd(state) ? state.pageCount : Math.max(1, Math.min(state.page, state.pageCount - 1))
  const { shown } = spreadsAround(state)

  return shown.includes(state.pageCount) ? state.pageCount : shown[0]
}

/** A place on a sheet, with `across` measured along the reading direction. */
type Landing = Omit<PageView, 'zoom'>

const AT_START: Landing = { across: 0, down: 0 }
/** At the top of the last column. */
const AT_FAR_EDGE: Landing = { across: 1, down: 0 }
const AT_END: Landing = { across: 1, down: 1 }

function landed(state: ReaderState, { across, down }: Landing): PageView {
  return { ...state.view, across: fromLeft(state, across), down }
}

export function resizeStage(stage: Size): ReaderChange {
  return state => {
    if (stage.width === state.stage.width && stage.height === state.stage.height) return state
    const resized = { ...state, stage, settles: false }
    if (!isScrolled(state)) return resized
    if (state.stage.width === 0) return scrolledTo(resized, { x: 0, y: stripOf(resized).tops[state.page - 1] }, state.page)

    // What stood at the upper edge stays there.
    const [before, after] = [stripOf(state), stripOf(resized)]
    const first = pageAtHeight(before, state.scroll.top)
    const inside = (state.scroll.top - before.tops[first - 1]) * after.width / before.width

    return scrolledTo(resized, { x: state.scroll.left, y: after.tops[first - 1] + inside }, state.page)
  }
}

/** Who reads has come to another place of the strip. A new height of the stage counts as a turn. */
function readTo(state: ReaderState, { top, left }: { top: number; left: number }): ReaderState {
  const moved = scrolledTo(state, { x: left, y: top })
  if (Math.abs(moved.scroll.top - state.scroll.top) < 1 && Math.abs(moved.scroll.left - state.scroll.left) < 1) return state
  const isFar = Math.abs(moved.scroll.top - state.scroll.countedAt) >= state.stage.height

  return {
    ...moved,
    scroll: { ...moved.scroll, countedAt: isFar ? moved.scroll.top : state.scroll.countedAt },
    ...READ,
    ...afterTurns(state, state.turnsSinceJump + (isFar ? 1 : 0)),
    findRun: isFar ? null : state.findRun,
  }
}

/** The browser has scrolled the stage for a hand, and the reader follows. */
export function scrollStage(to: { top: number; left: number }): ReaderChange {
  return state => {
    const read = isScrolled(state) ? readTo(state, to) : state

    return read === state ? state : { ...read, scroll: { ...read.scroll, isOrdered: false }, settles: false }
  }
}

/** A mouse drags the page, or the strip, which tells where somebody reads. */
export function dragPage(by: Point): ReaderChange {
  return state => {
    if (!isScrolled(state)) return movePage(by)(state)
    const read = readTo(state, { top: state.scroll.top - by.y, left: state.scroll.left - by.x })

    return read === state ? state : { ...read, settles: false }
  }
}

/** Goes on in the strip by a share of the stage. */
function scrollOn(state: ReaderState, share: number): ReaderState {
  const read = readTo(state, { top: state.scroll.top + share * state.stage.height, left: state.scroll.left })

  return read === state ? state : { ...read, settles: true }
}

/** Somebody reads at the shown page. */
const READ = { turned: true, isLook: false } as const

/** What a number of turns since the last jump leaves of the way back. */
function afterTurns(state: ReaderState, turns: number): Pick<ReaderState, 'turnsSinceJump' | 'jumps'> {
  return { turnsSinceJump: turns, jumps: turns < FORGETS_JUMPS_AFTER ? state.jumps : [] }
}

/** Turns to the spread before or after. At the ends of the issue nothing turns. The zoom stays. */
export function turnPage(step: 1 | -1, landing = AT_START): ReaderChange {
  return state => {
    if (isScrolled(state)) return scrollOn(state, step * PAGE_STEP)
    const { before, after } = spreadsAround(state)
    const next = step > 0 ? after : before
    if (!next) return { ...state, swipe: 0, settles: true }

    return {
      ...state,
      page: next[0],
      view: landed(state, landing),
      swipe: 0,
      settles: true,
      forward: step > 0,
      ...READ,
      ...afterTurns(state, state.turnsSinceJump + 1),
      findRun: null,
    }
  }
}

/** Turns to the page at one side of the shown one. An earlier one shows the edge at which it was left. */
function turnToSide(side: Side): ReaderChange {
  return state => side === sideOfNext(state) ? turnPage(1)(state) : turnPage(-1, AT_FAR_EDGE)(state)
}

const leftPage = ({ page, turned, isLook, stage, layout, view, scroll }: ReaderState): LeftPage => (
  { page, turned, isLook, stage, layout, view, scroll }
)

/** Shows `page` without movement. Of two pages that are larger than the stage, the wanted one comes into view. */
function openAt(state: ReaderState, page: number): ReaderState {
  const moved = { ...state, page, swipe: 0, settles: false, forward: page > state.page }
  if (isScrolled(state)) {
    const top = stripOf(state).tops[page - 1]
    const there = scrolledTo(moved, { x: state.scroll.left, y: top }, page)

    return { ...there, scroll: { ...there.scroll, countedAt: there.scroll.top } }
  }
  const isSecondPage = spreadsAround(moved).shown.indexOf(page) > 0

  return { ...moved, view: landed(state, isSecondPage ? AT_FAR_EDGE : AT_START) }
}

/** Shows a page as a jump has left it. In another layout it begins where every page does. */
function openAsLeft(state: ReaderState, { page, layout, stage, view, scroll }: LeftPage): ReaderState {
  const opened = openAt(state, page)
  if (isScrolled({ layout }) !== isScrolled(state)) return opened
  if (!isScrolled(state)) return { ...opened, view: seen(opened, view) }

  // The stage can have another width by now.
  return resizeStage(state.stage)({ ...opened, stage, view, scroll: { ...scroll, isOrdered: true, countedAt: scroll.top } })
}

/** Jumps to a page, and remembers the one before when it goes out of sight. */
export function goToPage(wanted: number): ReaderChange {
  return state => {
    const page = Math.min(state.pageCount, Math.max(1, wanted))
    // Of pages that scroll the shown one can have gone on past its beginning.
    if (page === state.page && !isScrolled(state)) return state
    if (spreadsAround(state).shown.includes(page)) return openAt(state, page)

    return {
      ...openAt(state, page),
      turned: false,
      isLook: true,
      jumps: [...state.jumps, leftPage(state)],
      turnsSinceJump: 0,
      findRun: null,
    }
  }
}

/** Each find is a look of its own, also those that share one way back. That one remembers whether somebody has read at a find. */
function nextFind(state: ReaderState, page: number): ReaderState {
  const next = openAt(state, page)
  if (spreadsAround(state).shown.includes(page)) return next
  const left = state.jumps.at(-1)
  const jumps = left && state.turned ? [...state.jumps.slice(0, -1), { ...left, turned: true }] : state.jumps

  return { ...next, turned: false, isLook: true, jumps }
}

/** Ends the steps through the finds of a search, so that those of the next one have a way back of their own. */
export function endFindRun(): ReaderChange {
  return state => state.findRun === null ? state : { ...state, findRun: null }
}

/** Goes to a page with a find. The steps that follow replace this one, so that one way back leads to where the search began. */
export function goToFind(page: number): ReaderChange {
  return state => {
    const hasWayBack = state.findRun?.hasWayBack ?? false
    const next = hasWayBack ? nextFind(state, page) : goToPage(page)(state)

    return { ...next, findRun: { hasWayBack: hasWayBack || next.jumps.length > state.jumps.length } }
  }
}

/** The page that the way back leads to, or null when no jump is left. */
export function returnPage({ jumps }: ReaderState): number | null {
  return jumps.at(-1)?.page ?? null
}

/** Goes back to the page before the last jump, as large as it was and at the same place. A place that was reported since then gives way to that page, unless that was only looked at. */
export function goBack(): ReaderChange {
  return state => {
    const left = state.jumps.at(-1)
    if (!left) return state

    return {
      ...openAsLeft(state, left),
      turned: !left.isLook && (state.turned || left.turned),
      isLook: left.isLook,
      jumps: state.jumps.slice(0, -1),
      turnsSinceJump: 0,
      findRun: null,
    }
  }
}

/** Somebody who has looked at the pages for a while reads there, also without a turn. */
export function stayHere(): ReaderChange {
  return state => ({ ...state, ...READ })
}

export function chooseFit(fit: PageFit): ReaderChange {
  return state => ({ ...state, fit, view: seen({ ...state, fit }, FITTED), settles: true })
}

export function chooseLayout(layout: PageLayout): ReaderChange {
  return state => {
    if (layout === state.layout) return state
    const chosen = { ...state, layout, settles: false }
    if (!isScrolled(state) && !isScrolled(chosen)) return chosen
    const fitted = { ...chosen, view: FITTED }

    return isScrolled(fitted) ? openAt(fitted, state.page) : { ...fitted, view: seen(fitted, FITTED) }
  }
}

export function shiftPairs(): ReaderChange {
  return state => ({ ...state, shifted: !state.shifted, settles: false })
}

/** The pages of a pair change places. The one in the middle of the stage stays where it is, as far as the pair reaches. */
export function chooseDirection(rightToLeft: boolean): ReaderChange {
  return state => {
    if (rightToLeft === state.rightToLeft) return state
    const { width, height } = state.stage
    const page = pageAt(state, { x: width / 2, y: height / 2 })
    const leftIn = (one: ReaderState) => page === null ? 0 : placePage(one, spreadsAround(one).shown, 0, page).left
    const turned: ReaderState = { ...state, rightToLeft, swipe: 0, settles: false }

    return movePage({ x: leftIn(state) - leftIn(turned), y: 0 })(turned)
  }
}

/** Follows two fingers, or the wheel: `start` is the view that `zoom` and `from` were measured in. */
export function zoomTo(zoom: number, from: Point, to: Point, start?: ZoomStart): ReaderChange {
  return state => {
    if (isScrolled(state)) return zoomStrip(state, zoom, from, to, start)

    return {
      ...state,
      view: seen(state, zoomSheet(state.stage, shownSize(state), start?.view ?? state.view, zoom, from, to)),
      swipe: 0,
      settles: false,
    }
  }
}

/** What two fingers began with. */
export type ZoomStart = Pick<ReaderState, 'view' | 'scroll'>

/** The gaps between the pages keep their size, so the place is reckoned from the page that it is on. */
function zoomStrip(state: ReaderState, wanted: number, from: Point, to: Point, start: ZoomStart = state): ReaderState {
  const begun = { ...state, ...start }
  const zoomed = { ...state, view: { ...FITTED, zoom: Math.min(MAX_ZOOM, Math.max(1, wanted)) }, settles: false }
  const page = pageAtHeight(stripOf(begun), begun.scroll.top + from.y)
  const [before, after] = [placePage(begun, [page], 0, page), placePage({ ...zoomed, scroll: { ...state.scroll, top: 0, left: 0 } }, [page], 0, page)]
  const point = {
    x: (from.x - before.left) * after.width / before.width,
    y: (from.y - before.top) * after.height / before.height,
  }

  return scrolledTo(zoomed, { x: point.x - to.x, y: after.top + point.y - to.y })
}

export function zoomBy(factor: number, at: Point): ReaderChange {
  return state => zoomTo(state.view.zoom * factor, at, at)(state)
}

/** Whether the page is larger than the member chose. */
export const isEnlarged = ({ view }: ReaderState): boolean => view.zoom > 1

/** Leads back from an enlarged page, with what is in the middle of the stage kept there as far as the page reaches. */
export function endZoom(): ReaderChange {
  return state => {
    const { width, height } = state.stage
    const middle = { x: width / 2, y: height / 2 }

    return { ...zoomTo(1, middle, middle)(state), settles: true }
  }
}

/** A double tap: into the page at the point, and back to the page that fits. */
export function zoomInOrOut(at: Point): ReaderChange {
  return state => ({
    ...zoomTo(state.view.zoom > 1 ? 1 : TAP_ZOOM, at, at)(state),
    settles: true,
  })
}

/** A double tap on a column of text: it fills the width, with the line under the finger in the middle, and goes back with the next one. */
export function fitColumn(page: number, { left, right, line }: Column, at: Point): ReaderChange {
  return state => {
    const box = placeBox(state, page, [left, line, right, line])
    const zoom = Math.min(MAX_ZOOM, state.view.zoom * state.stage.width * COLUMN_SHARE / box.width)
    if (state.view.zoom > 1 || zoom < WORTH_FITTING) return zoomInOrOut(at)(state)
    const from = { x: box.left + box.width / 2, y: box.top }

    return { ...zoomTo(zoom, from, { x: state.stage.width / 2, y: state.stage.height / 2 })(state), settles: true }
  }
}

/** Leads to a find. Where the lines of a page that fits are too low to be read, the column of the find fills the width. */
export function showFind(page: number, find: Box, column: Column): ReaderChange {
  return state => {
    const fitted = isEnlarged(state) ? endZoom()(state) : state
    if (placeBox(fitted, page, [0, 0, 0, column.lineHeight]).height >= LEAST_LINE) return bringIntoSight(page, find)(state)
    const { left, top, width, height } = placeBox(fitted, page, find)

    return fitColumn(page, column, { x: left + width / 2, y: top + height / 2 })(fitted)
  }
}

/** A page that cannot move leaves the state as it is, so nothing is drawn again. */
export function movePage(by: Point): ReaderChange {
  return state => {
    if (isScrolled(state)) {
      const moved = scrolledTo(state, { x: state.scroll.left - by.x, y: state.scroll.top - by.y })
      const isSame = moved.scroll.top === state.scroll.top && moved.scroll.left === state.scroll.left

      return isSame ? state : { ...moved, settles: false }
    }
    const view = seen(state, moveSheet(state.stage, shownSize(state), state.view, by))
    const moved = view.across !== state.view.across || view.down !== state.view.down

    return moved ? { ...state, view, settles: false } : state
  }
}

/** Follows a finger that may turn the page. Past the ends of the issue the page stays where it is. */
export function swipePage(by: number): ReaderChange {
  return state => {
    const { before, after } = spreadsAround(state)
    const open = by * sideOfNext(state) < 0 ? after : before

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

    return turnToSide(swipe < 0 ? 1 : -1)(state)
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
    const onward = sideOfNext(state)
    const hasColumn = (step: 1 | -1) => step === onward ? room.right : room.left
    const goToColumn = (step: 1 | -1, down: number): ReaderState => {
      const moved = move(-step * onward * width * PAGE_STEP, 0)

      return { ...moved, view: { ...moved.view, down } }
    }

    if (isScrolled(state)) {
      if (key === 'ArrowDown') return scrollOn(state, ARROW_STEP)
      if (key === 'ArrowUp') return scrollOn(state, -ARROW_STEP)
      if (key === 'PageDown' || key === ' ') return turnPage(1)(state)
      if (key === 'PageUp') return turnPage(-1)(state)
      if (key === 'ArrowRight' && !room.right) return turnPage(onward)(state)
      if (key === 'ArrowLeft' && !room.left) return turnPage(onward === 1 ? -1 : 1)(state)
      if (key === '0') return zoomTo(1, middle, middle)(state)
    }

    switch (key) {
      case 'ArrowRight':
        return room.right ? move(-width * ARROW_STEP, 0) : turnToSide(1)(state)
      case 'ArrowLeft':
        return room.left ? move(width * ARROW_STEP, 0) : turnToSide(-1)(state)
      case 'ArrowDown':
        return room.down ? move(0, -height * ARROW_STEP) : turnPage(1)(state)
      case 'ArrowUp':
        return room.up ? move(0, height * ARROW_STEP) : turnPage(-1, AT_END)(state)
      case 'PageDown':
      case ' ':
        if (room.down) return move(0, -height * PAGE_STEP)
        return hasColumn(1) ? goToColumn(1, 0) : turnPage(1)(state)
      case 'PageUp':
        if (room.up) return move(0, height * PAGE_STEP)
        return hasColumn(-1) ? goToColumn(-1, 1) : turnPage(-1, AT_END)(state)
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
        return { ...state, view: seen(state, FITTED), settles: true }
    }
  }
}
