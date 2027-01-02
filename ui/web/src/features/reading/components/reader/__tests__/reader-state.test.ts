import { describe, expect, it } from 'vitest'
import {
  bringIntoSight,
  chooseDirection,
  chooseFit,
  chooseLayout,
  dragPage,
  endFindRun,
  endZoom,
  goBack,
  goToFind,
  goToPage,
  hangsAtLeft,
  isAtEnd,
  movePage,
  openReader,
  pageAt,
  placeBox,
  placePage,
  placeSign,
  placeSpread,
  pointOnPage,
  pressKey,
  readPage,
  releaseSwipe,
  resizeStage,
  returnPage,
  scrollStage,
  shiftPairs,
  showFind,
  showsTwoPages,
  sideOfTap,
  sightOf,
  spreadsAround,
  swipePage,
  turnPage,
  stayHere,
  zoomBy,
  zoomInOrOut,
  zoomTo,
  type ReaderChange,
  type ReaderKey,
  type ReaderState,
} from '../reader-state'
import type { PageLayout } from '@/features/reader/lib/page-layouts'
import type { PageSizes } from '../page-spreads'
import { SIGHT_EDGE, SIGN_INSET, SIGN_WIDTH } from '@/features/reader/lib/thresholds'

const PHONE = { width: 390, height: 700 }
const DESKTOP = { width: 1400, height: 800 }

interface OpenedAs {
  page?: number
  pageCount?: number
  rightToLeft?: boolean
}

function open(stage: { width: number; height: number }, { page = 1, pageCount = 12, rightToLeft }: OpenedAs): ReaderState {
  const pageSizes = Array.from({ length: pageCount }, () => [600, 800] as const)

  return resizeStage(stage)(openReader({ pageCount, pageSizes, page, rightToLeft }))
}

const reader = (stage: { width: number; height: number }, page?: number, pageCount?: number) => open(stage, { page, pageCount })

const after = (state: ReaderState, ...changes: ReaderChange[]) => changes.reduce((last, change) => change(last), state)
const shown = (state: ReaderState) => spreadsAround(state).shown
const place = (state: ReaderState) => placeSpread(state, shown(state), 0)

/**
 * What a test needs to run in both directions. The expectations of the tests are those from left to
 * right; from right to left everything lies on the other side of the stage.
 */
function direction(rightToLeft: boolean) {
  const side = rightToLeft ? -1 : 1

  return {
    reader: (stage: { width: number; height: number }, page?: number) => open(stage, { page, rightToLeft }),
    onwardKey: rightToLeft ? 'ArrowLeft' : 'ArrowRight',
    backKey: rightToLeft ? 'ArrowRight' : 'ArrowLeft',
    /** A share of the way across a sheet, or a place on a stage of `whole` px where something `long` px wide begins. */
    across: (from: number, whole = 1, long = 0) => rightToLeft ? whole - from - long : from,
    /** How far a hand goes sideways. */
    by: (distance: number) => side * distance,
  } as const
}

const DIRECTIONS = [['left to right', direction(false)], ['right to left', direction(true)]] as const

/** Presses a key until another page is shown, and tells where the view stood before each press. */
function readWith(key: ReaderKey, start: ReaderState) {
  const visited: ReaderState[] = []
  let state = start
  while (state.page === start.page && visited.length < 100) {
    visited.push(state)
    state = pressKey(key)(state)
  }

  return { visited, next: state }
}

describe('opening an issue', () => {
  it('stands at the reported page, and at page 1 without one', () => {
    expect(openReader({ pageCount: 12, pageSizes: [], page: 7 }).page).toBe(7)
    expect(openReader({ pageCount: 12, pageSizes: [], page: null }).page).toBe(1)
  })

  it('stays inside an issue that has become shorter', () => {
    expect(openReader({ pageCount: 12, pageSizes: [], page: 40 }).page).toBe(12)
  })
})

describe('turning', () => {
  it('goes by one page on a narrow stage and by two on a wide one', () => {
    expect(shown(turnPage(1)(reader(PHONE)))).toEqual([2])
    expect(shown(after(reader(DESKTOP), turnPage(1), turnPage(1)))).toEqual([4, 5])
  })

  it('stays at both ends of the issue', () => {
    expect(shown(turnPage(-1)(reader(PHONE)))).toEqual([1])
    expect(shown(turnPage(1)(reader(PHONE, 12)))).toEqual([12])
  })

  it('keeps the page when the stage gets another width', () => {
    const wide = reader(DESKTOP, 7)
    expect(shown(wide)).toEqual([6, 7])
    expect(shown(resizeStage(PHONE)(wide))).toEqual([7])
  })

  it('shifts the pairs around the page', () => {
    expect(shown(shiftPairs()(reader(DESKTOP, 1)))).toEqual([1, 2])
    expect(shown(shiftPairs()(reader(DESKTOP, 7)))).toEqual([7, 8])
  })

  it('remembers the first page shown, and the last page as soon as it is in view', () => {
    expect(readPage(reader(DESKTOP, 7))).toBe(6)
    expect(readPage(reader(DESKTOP, 10, 11))).toBe(11)
  })

  it('goes no further than the issue when a number is typed', () => {
    expect(goToPage(400)(reader(PHONE)).page).toBe(12)
    expect(goToPage(-3)(reader(PHONE, 5)).page).toBe(1)
  })
})

describe('the way back after a jump', () => {
  it('leads to the page before the jump, and is gone after its use', () => {
    const jumped = goToPage(60)(reader(PHONE, 12, 100))
    expect(returnPage(jumped)).toBe(12)

    const back = goBack()(jumped)
    expect(back.page).toBe(12)
    expect(returnPage(back)).toBeNull()
    expect(goBack()(back)).toBe(back)
  })

  it('shows the page as large as it was and at the same place, whatever a find has enlarged', () => {
    const wide = { left: 800, right: 9200, line: 4050, lineHeight: 50 }
    const narrow = { ...wide, right: 3000 }
    const fitted = after(reader(PHONE, 12, 100), goToFind(20), showFind(20, [1000, 4000, 1400, 4050], narrow))
    expect(fitted.view.zoom).toBeGreaterThan(2)
    expect(goBack()(fitted).view).toEqual(reader(PHONE, 12, 100).view)

    const enlarged = after(reader(PHONE, 12, 100), zoomTo(3, { x: 100, y: 200 }, { x: 100, y: 200 }))
    const away = after(enlarged, goToPage(60), zoomTo(1, { x: 0, y: 0 }, { x: 0, y: 0 }))
    expect(goBack()(away)).toMatchObject({ page: 12, view: enlarged.view })
  })

  it('leads to the same place in pages that follow each other, also on a stage of another width', () => {
    const upperEdge = (state: ReaderState) => pointOnPage(state, 12, { x: 0, y: 0 }).y
    const read = after(reader(PHONE, 12, 100), chooseLayout('scroll'), dragPage({ x: 0, y: -200 }))
    const away = goToPage(60)(read)
    expect(goBack()(away).scroll).toMatchObject({ top: read.scroll.top, isOrdered: true })
    const wider = after(away, resizeStage({ width: 500, height: 700 }), goBack())
    expect(wider.page).toBe(read.page)
    // Less than half a pixel of the page apart.
    expect(Math.abs(upperEdge(wider) - upperEdge(read))).toBeLessThan(5)
    // In pages that turn the one that was left is shown.
    expect(after(away, chooseLayout('one'), goBack())).toMatchObject({ page: read.page, view: { zoom: 1 } })
  })

  it('leads through several jumps, the last one first', () => {
    const jumped = after(reader(PHONE, 12, 100), goToPage(60), pressKey('End'), pressKey('Home'))
    expect([1, 2, 3].map(count => after(jumped, ...Array.from({ length: count }, () => goBack())).page)).toEqual([100, 60, 12])
  })

  it('is not there for a turn, and stays when the member turns after a jump', () => {
    expect(returnPage(turnPage(1)(reader(PHONE, 12, 100)))).toBeNull()
    expect(returnPage(after(reader(PHONE, 12, 100), goToPage(60), turnPage(1), turnPage(1)))).toBe(12)
  })

  it('goes away after five turns, and a second jump before that keeps the first', () => {
    const jumped = after(reader(PHONE, 12, 100), goToPage(40))
    const turned = after(jumped, ...Array.from({ length: 4 }, () => turnPage(1)))
    expect(returnPage(turned)).toBe(12)
    expect(returnPage(after(turned, turnPage(-1)))).toBeNull()

    const again = after(jumped, turnPage(1), turnPage(1), goToPage(60))
    expect(again.jumps).toHaveLength(2)
    const stillThere = after(again, ...Array.from({ length: 4 }, () => turnPage(1)))
    expect(stillThere.jumps).toHaveLength(2)
    expect(after(stillThere, turnPage(1)).jumps).toEqual([])
    // One that led back begins to count anew.
    const back = after(stillThere, goBack(), turnPage(1), turnPage(1))
    expect(returnPage(back)).toBe(12)
  })

  it('leads to where a search began, whatever the number of its steps', () => {
    const found = after(reader(PHONE, 12, 100), goToFind(20), goToFind(40), goToFind(60))
    expect(found.page).toBe(60)
    expect(found.jumps.map(({ page }) => page)).toEqual([12])
    expect(after(found, goBack()).page).toBe(12)

    // Who reads on in between has another place to go back to.
    // Who stays at a find reads there, and the next one is a look again.
    const stayed = after(found, stayHere())
    expect(stayed.turned).toBe(true)
    expect(after(stayed, goToFind(80)).turned).toBe(false)

    const readOn = after(found, turnPage(1), goToFind(80))
    expect(readOn.jumps.map(({ page }) => page)).toEqual([12, 61])
    // Another search has a way back of its own.
    expect(after(found, endFindRun(), goToFind(80)).jumps.map(({ page }) => page)).toEqual([12, 60])
    // A find on the page in sight leaves no way back, and the next one does.
    const atHome = after(reader(PHONE, 12, 100), goToFind(12))
    expect(atHome.jumps).toEqual([])
    expect(returnPage(after(atHome, goToFind(40)))).toBe(12)
  })

  it('is not needed for a page that is in sight already', () => {
    const pair = reader(DESKTOP, 40, 100)
    expect(shown(pair)).toEqual([40, 41])

    const beside = goToPage(41)(pair)
    expect(beside.page).toBe(41)
    expect(shown(beside)).toEqual([40, 41])
    expect(returnPage(beside)).toBeNull()
  })

  it('leads from the last page back when a mark lies past the end', () => {
    const jumped = goToPage(120)(reader(PHONE, 12, 100))
    expect(jumped.page).toBe(100)
    expect(returnPage(jumped)).toBe(12)
  })
})

describe('the place that is remembered', () => {
  it('is a page that the member turned to, not one that a link or a jump opened', () => {
    const opened = reader(PHONE, 12, 100)
    expect(opened.turned).toBe(false)
    expect(turnPage(1)(opened).turned).toBe(true)
    expect(after(opened, turnPage(1), goToPage(60)).turned).toBe(false)
    expect(after(opened, goToPage(60), turnPage(1)).turned).toBe(true)
  })

  it('stays at page 12 after a look at the last page', () => {
    const looked = after(reader(PHONE, 11, 100), turnPage(1), pressKey('End'))
    expect(looked).toMatchObject({ page: 100, turned: false })
    expect(goBack()(looked)).toMatchObject({ page: 12, turned: true })
  })

  it('returns with the member who read on elsewhere and goes back', () => {
    const elsewhere = after(reader(PHONE, 12, 100), goToPage(60), turnPage(1))
    expect(goBack()(elsewhere)).toMatchObject({ page: 12, turned: true })
  })

  it('does not come about by going back alone', () => {
    expect(after(reader(PHONE, 12, 100), goToPage(60), goBack()).turned).toBe(false)
  })

  it('is none that was only looked at, also on the way back to it', () => {
    const lookedAtEnd = after(reader(PHONE, 12, 100), pressKey('End'), goToPage(50), turnPage(1))
    expect(goBack()(lookedAtEnd)).toMatchObject({ page: 100, turned: false, isLook: true })
    // From there the way leads on to where somebody read.
    expect(after(lookedAtEnd, goBack(), goBack())).toMatchObject({ page: 12, isLook: false })
    const asked = resizeStage(PHONE)(openReader({ pageCount: 100, pageSizes: lookedAtEnd.pageSizes, page: 100, isLook: true }))
    expect(after(asked, goToPage(50), turnPage(1), goBack())).toMatchObject({ page: 100, turned: false, isLook: true })
  })

  it('is the page before a search again, when somebody has stayed at a find in between', () => {
    const found = after(reader(PHONE, 12, 100), goToFind(40), stayHere(), goToFind(100))
    expect(found).toMatchObject({ page: 100, turned: false, isLook: true })
    expect(goBack()(found)).toMatchObject({ page: 12, turned: true, isLook: false })
  })

  it('is kept when the other page of the pair is chosen', () => {
    expect(after(reader(DESKTOP, 38, 100), turnPage(1), goToPage(41)).turned).toBe(true)
  })
})

describe('the pages side by side', () => {
  const at = (width: number, layout: PageLayout) => (
    showsTwoPages(chooseLayout(layout)(reader({ width, height: 800 }, 4)))
  )

  it('are two from 880 px on where they have to fit', () => {
    expect(at(879, 'fitting')).toBe(false)
    expect(at(880, 'fitting')).toBe(true)
  })

  it('are as many as the member chose, whatever the width', () => {
    expect([at(879, 'two'), at(880, 'two')]).toEqual([true, true])
    expect([at(879, 'one'), at(880, 'one')]).toEqual([false, false])
  })

  it('keep the page when the choice changes', () => {
    const pair = goToPage(5)(reader(DESKTOP, 4))
    expect(shown(pair)).toEqual([4, 5])
    expect(shown(chooseLayout('one')(pair))).toEqual([5])
  })
})

describe('a tap at the edge', () => {
  const side = (x: number, state: ReaderState) => sideOfTap(state, { x, y: 300 })

  it('leads to that side from an eighth of one page on, and nowhere in the middle', () => {
    const phone = reader(PHONE, 4)
    expect([side(48, phone), side(49, phone)]).toEqual([-1, null])
    expect([side(341, phone), side(342, phone)]).toEqual([null, 1])
    // Two pages of 700 px.
    const pair = reader(DESKTOP, 4)
    expect([side(87, pair), side(88, pair), side(1313, pair)]).toEqual([-1, null, 1])
  })

  it('leads nowhere where no page follows, unless the page itself goes on there', () => {
    const first = reader(PHONE, 1)
    expect(side(10, first)).toBeNull()
    expect(side(380, first)).toBe(1)
    const enlarged = zoomInOrOut({ x: 200, y: 300 })(first)
    expect(side(10, enlarged)).toBe(-1)
  })
})

describe('the boxes on a page', () => {
  it('lie on the stage as the picture does, and a point of the stage lies on one page', () => {
    const pair = reader(DESKTOP, 4)
    expect(placeBox(pair, 5, [5000, 2500, 10_000, 5000])).toEqual({ left: 1000, top: 200, width: 300, height: 200 })
    expect(pointOnPage(pair, 5, { x: 1000, y: 200 })).toEqual({ x: 5000, y: 2500 })
    expect([50, 400, 1000, 1350].map(x => pageAt(pair, { x, y: 200 }))).toEqual([null, 4, 5, null])
  })

  it('lie on the page that has changed its place, from right to left', () => {
    const pair = open(DESKTOP, { page: 4, rightToLeft: true })
    expect(placeBox(pair, 5, [5000, 2500, 10_000, 5000])).toEqual({ left: 400, top: 200, width: 300, height: 200 })
    expect(pointOnPage(pair, 5, { x: 400, y: 200 })).toEqual({ x: 5000, y: 2500 })
    expect([50, 400, 1000, 1350].map(x => pageAt(pair, { x, y: 200 }))).toEqual([null, 5, 4, null])
  })

  it('are in sight as far as the stage shows the page', () => {
    expect(sightOf(reader(PHONE, 4), 4)).toEqual([0, 0, 10_000, 10_000])
    const [left, top, right, bottom] = sightOf(after(reader(PHONE, 4), zoomBy(2, { x: 0, y: 350 })), 4)
    expect([left, right]).toEqual([0, 5000])
    expect(top).toBeGreaterThan(0)
    expect(bottom).toBeLessThan(10_000)
  })

  it('come into sight clear of the edges, and nothing moves for one that is there', () => {
    const wide = chooseFit('width')(reader(DESKTOP, 4))
    const below = [1000, 9000, 3000, 9200] as [number, number, number, number]
    const moved = bringIntoSight(4, below)(wide)
    const { top, height } = placeBox(moved, 4, below)
    expect(top + height).toBeCloseTo(DESKTOP.height - SIGHT_EDGE)
    expect(bringIntoSight(4, below)(moved)).toBe(moved)

    const above = [1000, 1000, 3000, 1200] as [number, number, number, number]
    expect(placeBox(bringIntoSight(4, above)(moved), 4, above).top).toBeCloseTo(SIGHT_EDGE)
    expect(bringIntoSight(9, above)(moved)).toBe(moved)
  })
})

describe.each(DIRECTIONS)('the sign of a bookmark, %s', (_, { reader: opened, across }) => {
  const atLeft = (edge: number) => edge + SIGN_INSET
  const atRight = (edge: number) => edge - SIGN_INSET - SIGN_WIDTH

  it('stands in the upper outer corner of each page of a pair, and at the right of a page alone', () => {
    // Both pages are 600 px wide and as high as the stage, so 100 px are free on both sides.
    const pair = opened(DESKTOP, 4)
    expect(placeSign(pair, [4, 5], 0, 4)).toEqual({ x: across(atLeft(100), 1400, SIGN_WIDTH), y: 0 })
    expect(placeSign(pair, [4, 5], 0, 5)).toEqual({ x: across(atRight(1300), 1400, SIGN_WIDTH), y: 0 })

    // A phone leaves 90 px free above and below the page.
    expect(placeSign(opened(PHONE, 4), [4], 0, 4)).toEqual({ x: atRight(390), y: 90 })
  })

  it('stays inside the part of a larger page that can be seen, and goes with a page out of sight', () => {
    const zoomed = after(opened(PHONE, 4), zoomBy(3, { x: 0, y: 350 }))
    expect(placeSign(zoomed, [4], 0, 4)).toEqual({ x: atRight(390), y: 0 })

    const atFirstPage = after(opened(DESKTOP, 4), zoomBy(4, { x: across(100, 1400), y: 0 }))
    expect(placeSign(atFirstPage, [4, 5], 0, 4)).not.toBeNull()
    expect(placeSign(atFirstPage, [4, 5], 0, 5)).toBeNull()
  })
})

describe('fitting and zooming', () => {
  it('fits the page in the middle, or its width from the top', () => {
    const page = reader(DESKTOP)
    expect(place(page)).toEqual({ width: 600, height: 800, left: 400, top: 0 })
    expect(place(chooseFit('width')(page))).toEqual({ width: 1400, height: 1400 / 0.75, left: 0, top: -0 })
  })

  it('keeps what is under the pointer in its place', () => {
    const at = { x: 620, y: 300 }
    const before = reader(DESKTOP, 4)
    const zoomed = zoomBy(2.5, at)(before)
    const share = (state: ReaderState) => {
      const { left, top, width, height } = place(state)
      return { x: (at.x - left) / width, y: (at.y - top) / height }
    }

    expect(zoomed.view.zoom).toBe(2.5)
    expect(share(zoomed).x).toBeCloseTo(share(before).x)
    expect(share(zoomed).y).toBeCloseTo(share(before).y)
  })

  it('goes from the fit to 400 % and no further', () => {
    const middle = { x: 195, y: 350 }
    expect(zoomBy(100, middle)(reader(PHONE)).view.zoom).toBe(4)
    expect(zoomBy(0.01, middle)(reader(PHONE)).view.zoom).toBe(1)
  })

  it('zooms in with a double tap and back with the next', () => {
    const zoomed = zoomInOrOut({ x: 100, y: 200 })(reader(PHONE))
    expect(zoomed.view.zoom).toBe(2.5)
    expect(zoomInOrOut({ x: 300, y: 500 })(zoomed).view).toEqual({ zoom: 1, across: 0, down: 0 })
  })

  it('goes back to the size that was chosen, and keeps the line in the middle where the page is still higher', () => {
    const wide = after(reader(PHONE, 3), chooseFit('width'), resizeStage({ width: 390, height: 300 }))
    const middle = (state: ReaderState) => pointOnPage(state, 3, { x: 195, y: 150 }).y
    const larger = after(wide, zoomTo(2, { x: 195, y: 290 }, { x: 195, y: 150 }))
    const back = endZoom()(larger)
    expect(back.view.zoom).toBe(1)
    expect(middle(back)).toBeCloseTo(middle(larger), 0)
  })

  it('fits the column of a find whose lines are too low to be read, and leaves others alone', () => {
    const phone = after(reader(PHONE, 3), goToPage(6))
    const column = { left: 5200, right: 9200, line: 4050, lineHeight: 100 }
    const find = [7000, 4000, 7600, 4100] as [number, number, number, number]
    const found = showFind(6, find, column)(phone)
    const fitted = placeBox(found, 6, [column.left, 4000, column.right, 4100])
    expect(fitted.left).toBeCloseTo(390 * 0.04, 0)
    expect(fitted.width).toBeCloseTo(390 * 0.92, 0)
    expect(fitted.top + fitted.height / 2).toBeCloseTo(350, 0)
    // It is still a look, and the next find has the width of its own column.
    expect([found.isLook, found.turned]).toEqual([true, false])
    const narrower = showFind(6, [1000, 2000, 1400, 2100], { left: 800, right: 3300, line: 2050, lineHeight: 100 })(found)
    expect(narrower.view.zoom).toBeGreaterThan(found.view.zoom)

    expect(showFind(6, find, { ...column, lineHeight: 400 })(phone)).toBe(phone)
    expect(after(reader(DESKTOP, 6), showFind(6, find, { ...column, lineHeight: 120 })).view.zoom).toBe(1)
  })

  it('stops a moved page at its edges', () => {
    const zoomed = zoomInOrOut({ x: 195, y: 350 })(reader(PHONE))
    const far = place(movePage({ x: -5000, y: -5000 })(zoomed))
    expect(far.left + far.width).toBeCloseTo(PHONE.width)
    expect(far.top + far.height).toBeCloseTo(PHONE.height)
    expect(place(movePage({ x: 5000, y: 5000 })(zoomed))).toMatchObject({ left: -0, top: -0 })
  })

})

describe.each(DIRECTIONS)('a larger page, %s', (_, { reader: opened, across }) => {
  it('keeps the zoom on the next page and starts where that is read from', () => {
    const zoomed = after(opened(PHONE, 3), zoomInOrOut({ x: 300, y: 600 }), turnPage(1))
    expect(zoomed.view).toEqual({ zoom: 2.5, across: across(0), down: 0 })
  })

  it('shows the wanted one of two pages after a jump', () => {
    const zoomed = after(opened(DESKTOP, 2), zoomInOrOut({ x: 700, y: 400 }))
    const inSight = (state: ReaderState) => pageAt(state, { x: 700, y: 400 })
    expect(inSight(goToPage(8)(zoomed))).toBe(8)
    expect(inSight(goToPage(9)(zoomed))).toBe(9)
    expect(inSight(after(zoomed, goToPage(9), goToPage(8)))).toBe(8)
  })

  it('is pulled in from the side that it is read from', () => {
    const zoomed = after(opened(PHONE, 5), zoomInOrOut({ x: 195, y: 350 }))
    const { width } = place(zoomed)
    // A page that has not come yet shows its first column, and one that is left its last.
    expect(placeSpread(zoomed, [6], 1).left).toBeCloseTo(across(0, 390, width))
    expect(placeSpread(zoomed, [4], -1).left).toBeCloseTo(across(390 - width, 390, width))
  })
})

describe.each(DIRECTIONS)('keys, %s', (_, { reader: opened, onwardKey, backKey, across }) => {
  it.each([onwardKey, 'ArrowDown', 'PageDown', ' '] as const)('%j turns a page that fits', key => {
    expect(shown(pressKey(key)(opened(DESKTOP)))).toEqual([2, 3])
  })

  it.each([backKey, 'ArrowUp', 'PageUp'] as const)('%j turns a page that fits back', key => {
    expect(shown(pressKey(key)(opened(DESKTOP, 4)))).toEqual([2, 3])
  })

  it('goes to both ends of the issue', () => {
    expect(pressKey('End')(opened(PHONE, 5)).page).toBe(12)
    expect(pressKey('Home')(opened(PHONE, 5)).page).toBe(1)
  })

  it('shows all of a zoomed page with Space alone before it turns', () => {
    const zoomed = after(opened(PHONE, 3), zoomInOrOut({ x: across(0, 390), y: 0 }))
    const { visited, next } = readWith(' ', zoomed)
    const corners = visited.map(({ view }) => `${Math.round(across(view.across))},${Math.round(view.down)}`)

    expect(corners).toEqual(expect.arrayContaining(['0,0', '0,1', '1,0', '1,1']))
    const columns = visited.map(({ view }) => across(view.across))
    expect(columns.toSorted((one, other) => one - other)).toEqual(columns)
    expect(next).toMatchObject({ page: 4, view: { zoom: 2.5, across: across(0), down: 0 } })
    // No strip of the page is skipped: each step is shorter than the stage.
    const tops = visited.filter(({ view }) => view.across === across(0)).map(state => -place(state).top)
    expect(Math.max(...tops.slice(1).map((top, index) => top - tops[index]))).toBeLessThan(PHONE.height)
  })

  it('goes back the way it came with Page Up', () => {
    const start = after(opened(PHONE, 3), zoomInOrOut({ x: across(0, 390), y: 0 }))
    const back = pressKey('PageUp')(start)
    expect(back).toMatchObject({ page: 2, view: { zoom: 2.5, across: across(1), down: 1 } })
    const { visited, next } = readWith('PageUp', back)
    expect(visited.map(({ view }) => Math.round(across(view.across)))).toContain(0)
    expect(next.page).toBe(1)
  })

  it('moves within a larger page before the arrows turn it, and back at the edge where it was left', () => {
    const zoomed = after(opened(PHONE, 3), zoomInOrOut({ x: across(0, 390), y: 0 }))
    const { visited, next } = readWith(onwardKey, zoomed)
    expect(visited.length).toBeGreaterThan(3)
    expect(next).toMatchObject({ page: 4, view: { across: across(0), down: 0 } })
    expect(pressKey(backKey)(next)).toMatchObject({ page: 3, view: { across: across(1), down: 0 } })
  })

  it('moves down a page that is as wide as the stage, and turns it at once sideways', () => {
    const wide = after(opened(DESKTOP, 4), chooseFit('width'))
    expect(pressKey('ArrowDown')(wide)).toMatchObject({ page: 4 })
    expect(pressKey('ArrowDown')(wide).view.down).toBeGreaterThan(0)
    expect(pressKey(onwardKey)(wide).page).toBe(6)
  })

  it('zooms by steps and returns to the fit', () => {
    const zoomed = after(reader(DESKTOP), pressKey('+'), pressKey('='))
    expect(zoomed.view.zoom).toBeCloseTo(1.5625)
    expect(pressKey('-')(zoomed).view.zoom).toBeCloseTo(1.25)
    expect(pressKey('0')(zoomed).view.zoom).toBe(1)
  })
})

describe.each(DIRECTIONS)('swiping, %s', (_, { reader: opened, across, by }) => {
  it('turns after a fifth of the width, or at once when it is quick', () => {
    const page = opened(PHONE, 5)
    expect(after(page, swipePage(by(-90)), releaseSwipe(0)).page).toBe(6)
    expect(after(page, swipePage(by(90)), releaseSwipe(0)).page).toBe(4)
    expect(after(page, swipePage(by(-20)), releaseSwipe(by(-0.8))).page).toBe(6)
  })

  it('stays after a short slow swipe, and after one that was thrown back', () => {
    const page = opened(PHONE, 5)
    expect(after(page, swipePage(by(-60)), releaseSwipe(by(-0.1)))).toMatchObject({ page: 5, swipe: 0 })
    expect(after(page, swipePage(by(-200)), releaseSwipe(by(0.8)))).toMatchObject({ page: 5, swipe: 0 })
  })

  it('follows the finger itself, and not past the ends of the issue', () => {
    expect(swipePage(by(-120))(opened(PHONE, 5)).swipe).toBe(by(-120))
    expect(swipePage(by(120))(opened(PHONE, 1)).swipe).toBe(0)
    expect(swipePage(by(-120))(opened(PHONE, 12)).swipe).toBe(0)
  })

  it('opens a larger page at the edge that comes in', () => {
    const zoomed = after(opened(PHONE, 5), zoomInOrOut({ x: 195, y: 350 }))
    expect(after(zoomed, swipePage(by(-90)), releaseSwipe(0)).view.across).toBe(across(0))
    expect(after(zoomed, swipePage(by(90)), releaseSwipe(0)).view.across).toBe(across(1))
  })
})

describe('another direction', () => {
  it('stands at once, keeps the page, and is no turn', () => {
    const turned = chooseDirection(true)({ ...reader(DESKTOP, 4), settles: true })
    expect(turned).toMatchObject({ page: 4, settles: false, turned: false, rightToLeft: true })
    expect(placeBox(turned, 4, [0, 0, 10_000, 10_000]).left).toBe(700)
    expect(chooseDirection(true)(turned)).toBe(turned)
  })

  // Each page covers the stage, so that no edge of the pair stops it.
  it.each([
    ['the first page of a pair', DESKTOP, { x: 400, y: 300 }, 4],
    ['the second page of a pair', DESKTOP, { x: 1000, y: 300 }, 5],
    ['a page alone', PHONE, { x: 200, y: 300 }, 4],
  ])('leaves %s where it stands when that is enlarged and in the middle', (_, stage, at, page) => {
    const enlarged = after(reader(stage, 4), zoomBy(4, at))
    expect(pageAt(enlarged, { x: stage.width / 2, y: stage.height / 2 })).toBe(page)
    const placeOf = (state: ReaderState) => placePage(state, shown(state), 0, page)
    const [before, turned] = [placeOf(enlarged), placeOf(chooseDirection(true)(enlarged))]
    expect(turned.left).toBeCloseTo(before.left)
    expect(turned.top).toBeCloseTo(before.top)
  })
})

/** Numbers that look random and are the same in every run. */
function numbersFrom(seed: number) {
  let last = seed

  return (below: number) => {
    last = (last * 1_103_515_245 + 12_345) % 2 ** 31
    return Math.floor(last / 2 ** 8) % below
  }
}

describe('from right to left', () => {
  const NARROW = { width: 400, height: 800 }
  const WIDE = { width: 1200, height: 800 }
  const [UPRIGHT, SQUARE, LYING] = [[400, 800], [780, 800], [1600, 800]] as const
  const SIZES: PageSizes = [UPRIGHT, UPRIGHT, SQUARE, UPRIGHT, LYING, UPRIGHT, UPRIGHT, SQUARE, SQUARE, UPRIGHT]
  const opened = (rightToLeft: boolean) => (
    resizeStage(NARROW)(openReader({ pageCount: SIZES.length, pageSizes: SIZES, page: 1, rightToLeft }))
  )

  it('begins at the right when a page that fits becomes a pair that does not', () => {
    const page = after(open(DESKTOP, { page: 4, rightToLeft: true }), chooseLayout('one'), zoomBy(2, { x: 700, y: 400 }))
    const pair = chooseLayout('two')(page)
    expect(placePage(pair, [4, 5], 0, 4)).toMatchObject({ left: 200, width: 1200 })
    const { visited } = readWith('PageDown', pair)
    expect(visited.map(state => pageAt(state, { x: 700, y: 400 }))).toContain(5)
  })

  it('everything is the mirror image of an issue from left to right, whatever is done', () => {
    const below = numbersFrom(7)
    let stage = NARROW
    let [usual, mirrored] = [opened(false), opened(true)]
    for (let step = 0; step < 4000; step++) {
      const [x, y, by, page, kind] = [below(stage.width), below(stage.height), below(600) - 300, below(10) + 1, below(18)]
      if (kind === 0) stage = stage === WIDE ? NARROW : WIDE
      const changeOn = (side: 1 | -1): ReaderChange => {
        const at = { x: side > 0 ? x : stage.width - x, y }
        const changes: ReaderChange[] = [
          resizeStage(stage),
          pressKey(side > 0 ? 'ArrowRight' : 'ArrowLeft'),
          pressKey(side > 0 ? 'ArrowLeft' : 'ArrowRight'),
          ...(['ArrowDown', 'ArrowUp', 'PageDown', 'PageUp', '+', '-', '0'] as const).map(pressKey),
          zoomInOrOut(at),
          movePage({ x: by * side, y: by }),
          state => after(state, swipePage(by * side), releaseSwipe(0)),
          goToPage(page),
          chooseFit(by > 0 ? 'width' : 'page'),
          chooseLayout((['one', 'two', 'fitting'] as const)[page % 3]),
          shiftPairs(),
          goBack(),
        ]

        return changes[kind]
      }
      ;[usual, mirrored] = [changeOn(1)(usual), changeOn(-1)(mirrored)]

      const { before, shown: here, after: next } = spreadsAround(usual)
      expect({ ...spreadsAround(mirrored), page: mirrored.page, settles: mirrored.settles }, `step ${step}, change ${kind}`)
        .toEqual({ before, shown: here, after: next, page: usual.page, settles: usual.settles })
      for (const [spread, side] of [[before, -1], [here, 0], [next, 1]] as const) {
        for (const one of spread ?? []) {
          const [place, there] = [placePage(usual, spread!, side, one), placePage(mirrored, spread!, side, one)]
          expect(there.left, `page ${one} after step ${step}, change ${kind}`).toBeCloseTo(stage.width - place.left - place.width, 5)
          expect(there.top).toBeCloseTo(place.top, 5)
        }
      }
    }
  })
})

describe('pages that follow each other', () => {
  /** Pages of 390 by 500 px with 8 px between them, in a stage of 390 by 800 px. */
  const strip = (page = 12, pageCount = 100) => after(
    openReader({ pageCount, pageSizes: Array.from({ length: pageCount }, () => [390, 500] as const), page, layout: 'scroll' }),
    resizeStage({ width: 390, height: 800 }),
  )
  const topOf = (page: number) => (page - 1) * 508
  const scrollTo = (top: number) => scrollStage({ top, left: 0 })

  it('open at the page that was shown, and keep it when they turn again', () => {
    const turning = after(reader(PHONE, 12, 100))
    const scrolled = after(turning, chooseLayout('scroll'))
    expect(scrolled.page).toBe(12)
    expect(placePage(scrolled, [12], 0, 12).top).toBeCloseTo(0, 5)
    expect(after(scrolled, chooseLayout('one')).page).toBe(12)
    expect(strip().scroll).toMatchObject({ top: topOf(12), isOrdered: true })
  })

  it('have the page in the middle of the stage as the shown one, and those beside it in sight', () => {
    const moved = after(strip(), scrollTo(topOf(12) + 450))
    expect(moved.page).toBe(13)
    expect(shown(moved)).toEqual([12, 13, 14])
    expect(moved.scroll.isOrdered).toBe(false)
    expect(shown(strip())).toEqual([12, 13])
    expect(shown(after(strip(), scrollTo(topOf(13) - 4)))).toEqual([13, 14])
  })

  it('move by 85 % of the stage with the Page keys and by a quarter with the arrows, and a hand counts as reading', () => {
    expect(after(strip(), pressKey('PageDown')).scroll.top).toBe(topOf(12) + 680)
    expect(after(strip(), pressKey('ArrowDown')).scroll.top).toBe(topOf(12) + 200)
    expect(after(strip(), pressKey('PageUp')).scroll.top).toBe(topOf(12) - 680)
    expect(after(strip(), pressKey('ArrowRight')).scroll.top).toBe(topOf(12) + 680)
    const rightToLeft = { ...strip(), rightToLeft: true }
    expect(after(rightToLeft, pressKey('ArrowLeft')).scroll.top).toBe(topOf(12) + 680)
    expect(strip().turned).toBe(false)
    expect(after(strip(), scrollTo(topOf(12) + 40)).turned).toBe(true)
  })

  it('call the issue read with the end of the last page alone', () => {
    const near = after(strip(99), scrollTo(topOf(99) + 150))
    expect(near.page).toBe(100)
    expect(isAtEnd(near)).toBe(false)
    expect(readPage(near)).toBe(99)
    const end = after(near, scrollTo(1_000_000))
    expect(isAtEnd(end)).toBe(true)
    expect(readPage(end)).toBe(100)
    expect(spreadsAround(end).after).toBeUndefined()
  })

  it('lead to a page with a way back, which goes after five heights of the stage', () => {
    const jumped = after(strip(), goToPage(40))
    expect(jumped.page).toBe(40)
    expect(jumped.scroll).toMatchObject({ top: topOf(40), isOrdered: true })
    expect(after(jumped, goBack()).scroll.top).toBe(topOf(12))
    const read = (heights: number) => after(jumped, ...Array.from({ length: heights * 8 }, (_, step) => scrollTo(topOf(40) + (step + 1) * 100)))
    expect(returnPage(read(4))).toBe(12)
    expect(returnPage(read(5))).toBeNull()
  })

  it('grow around what lies between two fingers, and go back to the width of the stage', () => {
    const at = { x: 100, y: 300 }
    const before = pointOnPage(strip(), 12, at)
    const larger = after(strip(), zoomTo(2, at, at))
    expect(placePage(larger, [12], 0, 12).width).toBe(780)
    const now = pointOnPage(larger, 12, at)
    expect([now.x, now.y].map(Math.round)).toEqual([before.x, before.y].map(Math.round))
    expect(after(larger, zoomInOrOut(at)).view.zoom).toBe(1)
  })

  it('keep what stands at the upper edge when the stage gets another width', () => {
    const wider = after(strip(), scrollTo(topOf(12) + 250), resizeStage({ width: 780, height: 800 }))
    expect(placePage(wider, [12], 0, 12).top).toBeCloseTo(-500, 0)
  })

  it('follow a mouse that drags them, which counts as reading, and have a find after that as a look', () => {
    const dragged = after(strip(), dragPage({ x: 0, y: -300 }))
    expect(dragged.scroll).toMatchObject({ top: topOf(12) + 300, isOrdered: true })
    expect(dragged).toMatchObject({ turned: true, isLook: false })
    const searched = after(strip(), goToFind(40), scrollTo(topOf(40) + 60), goToFind(100))
    expect(searched).toMatchObject({ turned: false, isLook: true })
  })

  it('go to the beginning of the page that is the shown one already', () => {
    const inside = after(strip(1), scrollTo(90))
    expect(inside.page).toBe(1)
    expect(after(inside, pressKey('Home')).scroll).toMatchObject({ top: 0, isOrdered: true })
  })

  it('count the heights from where a zoom, another stage or a find has led', () => {
    const found = after(strip(), goToFind(40), zoomTo(2, { x: 100, y: 300 }, { x: 100, y: 300 }))
    expect(found.scroll.countedAt).toBe(found.scroll.top)
    const readOn = after(found, scrollTo(found.scroll.top + 200))
    expect(readOn.findRun).not.toBeNull()
    expect(readOn.turnsSinceJump).toBe(0)
  })

  it('have every ribbon at the right, where the page is in sight', () => {
    const both = after(strip(), scrollTo(topOf(12) + 100))
    expect(shown(both)).toEqual([12, 13])
    for (const page of [12, 13]) expect(hangsAtLeft(both, shown(both), page)).toBe(false)
    expect(placeSign(both, shown(both), 0, 12)).toEqual({ x: 390 - SIGN_INSET - SIGN_WIDTH, y: 0 })
    expect(placeSign(both, shown(both), 0, 13)?.y).toBeCloseTo(408, 5)
  })

  it('have the column of a find fitted on a phone, which is still a look', () => {
    const phone = after(reader(PHONE), chooseLayout('scroll'), goToFind(6))
    const found = showFind(6, [7000, 4000, 7600, 4100], { left: 5200, right: 9200, line: 4050, lineHeight: 100 })(phone)
    const line = placeBox(found, 6, [5200, 4000, 9200, 4100])
    expect(line.width).toBeCloseTo(390 * 0.92, 0)
    expect(line.top + line.height / 2).toBeCloseTo(350, 0)
    expect([found.page, found.isLook, found.turned]).toEqual([6, true, false])
    expect(endZoom()(found)).toMatchObject({ page: 6, isLook: true, turned: false, view: { zoom: 1 } })
  })

  it('bring a find into sight', () => {
    const sought = after(strip(), goToPage(40), bringIntoSight(40, [1000, 9500, 2000, 9700]))
    const box = placeBox(sought, 40, [1000, 9500, 2000, 9700])
    expect(box.top).toBeGreaterThan(0)
    expect(box.top + box.height).toBeLessThan(800)
  })
})
