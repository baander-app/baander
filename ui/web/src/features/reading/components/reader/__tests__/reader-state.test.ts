import { describe, expect, it } from 'vitest'
import {
  bringIntoSight,
  chooseFit,
  chooseLayout,
  goBack,
  goToPage,
  movePage,
  openReader,
  pageAt,
  placeBox,
  placeSign,
  placeSpread,
  pointOnPage,
  pressKey,
  readPage,
  releaseSwipe,
  resizeStage,
  returnPage,
  shiftPairs,
  showsTwoPages,
  sightOf,
  spreadsAround,
  swipePage,
  turnPage,
  zoomBy,
  zoomInOrOut,
  type ReaderChange,
  type ReaderKey,
  type ReaderState,
} from '../reader-state'
import type { PageLayout } from '../page-spreads'
import { SIGHT_EDGE, SIGN_INSET, SIGN_WIDTH } from '../reader-thresholds'

const PHONE = { width: 390, height: 700 }
const DESKTOP = { width: 1400, height: 800 }

function reader(stage: { width: number; height: number }, page = 1, pageCount = 12): ReaderState {
  const pageSizes = Array.from({ length: pageCount }, () => [600, 800] as const)

  return resizeStage(stage)(openReader({ pageCount, pageSizes, page }))
}

const after = (state: ReaderState, ...changes: ReaderChange[]) => changes.reduce((last, change) => change(last), state)
const shown = (state: ReaderState) => spreadsAround(state).shown
const place = (state: ReaderState) => placeSpread(state, shown(state), 0)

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

  it('leads through several jumps, the last one first', () => {
    const jumped = after(reader(PHONE, 12, 100), goToPage(60), pressKey('End'), pressKey('Home'))
    expect([1, 2, 3].map(count => after(jumped, ...Array.from({ length: count }, () => goBack())).page)).toEqual([100, 60, 12])
  })

  it('is not there for a turn, and stays when the member turns after a jump', () => {
    expect(returnPage(turnPage(1)(reader(PHONE, 12, 100)))).toBeNull()
    expect(returnPage(after(reader(PHONE, 12, 100), goToPage(60), turnPage(1), turnPage(1)))).toBe(12)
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

  it('is kept when the other page of the pair is chosen', () => {
    expect(after(reader(DESKTOP, 38, 100), turnPage(1), goToPage(41)).turned).toBe(true)
  })
})

describe('the pages side by side', () => {
  const at = (width: number, layout: PageLayout) => (
    showsTwoPages(chooseLayout(layout)(reader({ width, height: 800 }, 4)))
  )

  it('are two from 900 px on where they have to fit', () => {
    expect(at(899, 'fitting')).toBe(false)
    expect(at(900, 'fitting')).toBe(true)
  })

  it('are as many as the member chose, whatever the width', () => {
    expect([at(899, 'two'), at(900, 'two')]).toEqual([true, true])
    expect([at(899, 'one'), at(900, 'one')]).toEqual([false, false])
  })

  it('keep the page when the choice changes', () => {
    const pair = goToPage(5)(reader(DESKTOP, 4))
    expect(shown(pair)).toEqual([4, 5])
    expect(shown(chooseLayout('one')(pair))).toEqual([5])
  })
})

describe('the boxes on a page', () => {
  it('lie on the stage as the picture does, and a point of the stage lies on one page', () => {
    const pair = reader(DESKTOP, 4)
    expect(placeBox(pair, 5, [5000, 2500, 10_000, 5000])).toEqual({ left: 1000, top: 200, width: 300, height: 200 })
    expect(pointOnPage(pair, 5, { x: 1000, y: 200 })).toEqual({ x: 5000, y: 2500 })
    expect([50, 400, 1000, 1350].map(x => pageAt(pair, { x, y: 200 }))).toEqual([null, 4, 5, null])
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

describe('the sign of a bookmark', () => {
  it('stands in the upper outer corner of each page of a pair, and at the right of a page alone', () => {
    // Both pages are 600 px wide and as high as the stage, so 100 px are free on both sides.
    const pair = reader(DESKTOP, 4)
    expect(placeSign(pair, [4, 5], 0, 4)).toEqual({ x: 100 + SIGN_INSET, y: 0 })
    expect(placeSign(pair, [4, 5], 0, 5)).toEqual({ x: 1300 - SIGN_INSET - SIGN_WIDTH, y: 0 })

    // A phone leaves 90 px free above and below the page.
    expect(placeSign(reader(PHONE, 4), [4], 0, 4)).toEqual({ x: 390 - SIGN_INSET - SIGN_WIDTH, y: 90 })
  })

  it('stays inside the part of a larger page that can be seen, and goes with a page out of sight', () => {
    const zoomed = after(reader(PHONE, 4), zoomBy(3, { x: 0, y: 350 }))
    expect(placeSign(zoomed, [4], 0, 4)).toEqual({ x: 390 - SIGN_INSET - SIGN_WIDTH, y: 0 })

    const atLeftPage = after(reader(DESKTOP, 4), zoomBy(4, { x: 100, y: 0 }))
    expect(placeSign(atLeftPage, [4, 5], 0, 4)).not.toBeNull()
    expect(placeSign(atLeftPage, [4, 5], 0, 5)).toBeNull()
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

  it('stops a moved page at its edges', () => {
    const zoomed = zoomInOrOut({ x: 195, y: 350 })(reader(PHONE))
    const far = place(movePage({ x: -5000, y: -5000 })(zoomed))
    expect(far.left + far.width).toBeCloseTo(PHONE.width)
    expect(far.top + far.height).toBeCloseTo(PHONE.height)
    expect(place(movePage({ x: 5000, y: 5000 })(zoomed))).toMatchObject({ left: -0, top: -0 })
  })

  it('keeps the zoom on the next page and starts at its top left', () => {
    const zoomed = after(reader(PHONE, 3), zoomInOrOut({ x: 300, y: 600 }), turnPage(1))
    expect(zoomed.view).toEqual({ zoom: 2.5, across: 0, down: 0 })
  })
})

describe('keys', () => {
  it.each(['ArrowRight', 'ArrowDown', 'PageDown', ' '] as const)('%j turns a page that fits', key => {
    expect(shown(pressKey(key)(reader(DESKTOP)))).toEqual([2, 3])
  })

  it.each(['ArrowLeft', 'ArrowUp', 'PageUp'] as const)('%j turns a page that fits back', key => {
    expect(shown(pressKey(key)(reader(DESKTOP, 4)))).toEqual([2, 3])
  })

  it('goes to both ends of the issue', () => {
    expect(pressKey('End')(reader(PHONE, 5)).page).toBe(12)
    expect(pressKey('Home')(reader(PHONE, 5)).page).toBe(1)
  })

  it('shows all of a zoomed page with Space alone before it turns', () => {
    const zoomed = after(reader(PHONE, 3), zoomInOrOut({ x: 0, y: 0 }))
    const { visited, next } = readWith(' ', zoomed)
    const corners = visited.map(({ view }) => `${Math.round(view.across)},${Math.round(view.down)}`)

    expect(corners).toEqual(expect.arrayContaining(['0,0', '0,1', '1,0', '1,1']))
    expect(next).toMatchObject({ page: 4, view: { zoom: 2.5, across: 0, down: 0 } })
    // No strip of the page is skipped: each step is shorter than the stage.
    const tops = visited.filter(({ view }) => view.across === 0).map(state => -place(state).top)
    expect(Math.max(...tops.slice(1).map((top, index) => top - tops[index]))).toBeLessThan(PHONE.height)
  })

  it('goes back the way it came with Page Up', () => {
    const start = after(reader(PHONE, 3), zoomInOrOut({ x: 0, y: 0 }))
    expect(pressKey('PageUp')(start)).toMatchObject({ page: 2, view: { zoom: 2.5, across: 1, down: 1 } })
  })

  it('moves down a page that is as wide as the stage, and turns it at once to the right', () => {
    const wide = after(reader(DESKTOP, 4), chooseFit('width'))
    expect(pressKey('ArrowDown')(wide)).toMatchObject({ page: 4 })
    expect(pressKey('ArrowDown')(wide).view.down).toBeGreaterThan(0)
    expect(pressKey('ArrowRight')(wide).page).toBe(6)
  })

  it('zooms by steps and returns to the fit', () => {
    const zoomed = after(reader(DESKTOP), pressKey('+'), pressKey('='))
    expect(zoomed.view.zoom).toBeCloseTo(1.5625)
    expect(pressKey('-')(zoomed).view.zoom).toBeCloseTo(1.25)
    expect(pressKey('0')(zoomed).view.zoom).toBe(1)
  })
})

describe('swiping', () => {
  it('turns after a fifth of the width, or at once when it is quick', () => {
    const page = reader(PHONE, 5)
    expect(after(page, swipePage(-90), releaseSwipe(0)).page).toBe(6)
    expect(after(page, swipePage(90), releaseSwipe(0)).page).toBe(4)
    expect(after(page, swipePage(-20), releaseSwipe(-0.8)).page).toBe(6)
  })

  it('stays after a short slow swipe, and after one that was thrown back', () => {
    const page = reader(PHONE, 5)
    expect(after(page, swipePage(-60), releaseSwipe(-0.1))).toMatchObject({ page: 5, swipe: 0 })
    expect(after(page, swipePage(-200), releaseSwipe(0.8))).toMatchObject({ page: 5, swipe: 0 })
  })

  it('does not follow a finger past the ends of the issue', () => {
    expect(swipePage(120)(reader(PHONE, 1)).swipe).toBe(0)
    expect(swipePage(-120)(reader(PHONE, 12)).swipe).toBe(0)
  })
})
