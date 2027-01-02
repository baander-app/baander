import { describe, expect, it } from 'vitest'
import { holds, NOTHING_SEEN, readingState, type ReadingState, type Sight } from '../reading-state'

function sightAt(section: number, from: number, to: number, by: Sight['by'], share = { start: 0.2, end: 0.3 }): Sight {
  const [start, end] = [{ section, character: from }, { section, character: to }]

  return {
    by,
    start,
    end,
    held: start,
    share,
    chapter: 0,
    pages: [{ start, end, text: '', box: { left: 0, top: 0, width: 800, height: 900 } }],
    around: { before: '', after: '' },
  }
}

const see = (state: ReadingState, sight: Sight, opensWhereRead = true) => readingState(state, { type: 'see', sight, opensWhereRead })
const opened = (opensWhereRead = true) => see(NOTHING_SEEN, sightAt(2, 0, 500, 'open'), opensWhereRead)

describe('what follows from the pages in sight', () => {
  it('reports nothing for a book that opens, and the first and the last character in sight after a turn', () => {
    expect(opened().stoodAt).toBeNull()

    const { stoodAt, hasTurned } = see(opened(), sightAt(2, 500, 900, 'turn'))
    expect(stoodAt).toEqual({ section: 2, character: 500, end: { section: 2, character: 900 } })
    expect(hasTurned).toBe(true)
  })

  it('leaves the reported place at the last page read while somebody only looks elsewhere', () => {
    const read = see(opened(), sightAt(2, 500, 900, 'turn'))
    const looked = see(read, sightAt(4, 0, 300, 'jump', { start: 0.9, end: 1 }))
    expect(looked.stoodAt).toBe(read.stoodAt)

    expect(see(looked, sightAt(3, 5000, 5600, 'turn')).stoodAt).toMatchObject({ section: 3, character: 5000 })
  })

  it('counts a book as read that opens whole, but not one that a search result opened at its end', () => {
    const whole = sightAt(1, 0, 300, 'open', { start: 0, end: 1 })

    expect(see(NOTHING_SEEN, whole).stoodAt).toMatchObject({ end: { section: 1, character: 300 } })
    expect(see(NOTHING_SEEN, whole, false).stoodAt).toBeNull()
  })

  it('leads back through several jumps, one after the other', () => {
    const first = see(opened(), sightAt(3, 0, 400, 'jump'))
    const second = see(first, sightAt(4, 0, 300, 'jump'))
    expect(second.jumps.map(({ held }) => held)).toEqual([{ section: 2, character: 0 }, { section: 3, character: 0 }])

    const returning = readingState(second, { type: 'goBack' })
    const returned = see(returning, sightAt(3, 0, 400, 'jump'))
    expect(returned.jumps.map(({ held }) => held)).toEqual([{ section: 2, character: 0 }])
    expect(see(returned, sightAt(2, 0, 500, 'jump')).jumps).toHaveLength(2)
  })

  it('leads nowhere back any more after five turns, and a jump before that keeps the earlier one', () => {
    const turn = (state: ReadingState, from: number) => see(state, sightAt(3, from, from + 400, 'turn'))
    const jumped = see(opened(), sightAt(3, 0, 400, 'jump'))
    const turned = [400, 800, 1200, 1600].reduce(turn, jumped)
    expect(turned.jumps).toHaveLength(1)
    expect(turn(turned, 2000).jumps).toEqual([])

    const again = see([400, 800].reduce(turn, jumped), sightAt(4, 0, 300, 'jump'))
    expect(again.jumps).toHaveLength(2)
    expect([400, 800, 1200, 1600].reduce(turn, again).jumps).toHaveLength(2)
  })

  it('counts five heights of the window where the pages scroll, in both directions', () => {
    const scrollTo = (state: ReadingState, from: number) => see(state, sightAt(3, from, from + 400, 'scroll'))
    const jumped = see(opened(), sightAt(3, 2000, 2400, 'jump'))
    // Many small movements within what has been in sight are no height.
    const nearby = [2100, 2200, 2300, 2200, 2100].reduce(scrollTo, jumped)
    expect(nearby.turnsSinceJump).toBe(0)

    const away = [2200, 2400, 2600, 2800, 3000, 3200, 3400, 3600].reduce(scrollTo, jumped)
    expect(away.turnsSinceJump).toBe(4)
    expect(away.jumps).toHaveLength(1)
    expect([3800, 4000].reduce(scrollTo, away).jumps).toEqual([])
    expect([1600, 1200, 800, 400, 0].reduce(scrollTo, jumped).jumps).toEqual([])
  })

  it('leads back to where a search began, whatever the number of its steps', () => {
    const step = (state: ReadingState, section: number) => see(readingState(state, { type: 'goToFind' }), sightAt(section, 0, 400, 'jump'))
    const found = [3, 4, 5].reduce(step, opened())
    expect(found.jumps.map(({ held }) => held)).toEqual([{ section: 2, character: 0 }])
    expect(found).toMatchObject({ isLooking: true, stoodAt: null, findRun: { hasWayBack: true } })

    // Two quick steps of which only the last one arrives.
    const quick = readingState(readingState(opened(), { type: 'goToFind' }), { type: 'goToFind' })
    expect(see(quick, sightAt(4, 0, 400, 'jump')).jumps).toHaveLength(1)

    // Who stays at a find reads there, and the next one is a look again.
    const stayed = readingState(found, { type: 'stay' })
    expect(stayed.isLooking).toBe(false)
    expect(step(stayed, 6).isLooking).toBe(true)

    const readOn = see(found, sightAt(5, 400, 800, 'turn'))
    expect(readOn.findRun).toBeNull()
    expect(step(readOn, 6).jumps).toHaveLength(2)
    // A link is a jump of its own.
    expect(see(found, sightAt(1, 0, 400, 'jump')).jumps).toHaveLength(2)
  })

  it('takes a longer stay for reading, after a jump and where a search result opened', () => {
    const looked = see(opened(), sightAt(3, 0, 400, 'jump'))
    expect(opened().isLooking).toBe(false)
    expect(looked.isLooking).toBe(true)
    expect(opened(false).isLooking).toBe(true)
    expect(see(looked, sightAt(3, 0, 200, 'layout')).isLooking).toBe(true)
    expect(see(looked, sightAt(3, 400, 800, 'turn')).isLooking).toBe(false)

    const stayed = readingState(looked, { type: 'stay' })
    expect(stayed).toMatchObject({ isLooking: false, hasTurned: true, stoodAt: { section: 3, character: 0 } })
  })

  it('stands again where somebody read before a jump once they are back there', () => {
    const read = see(opened(), sightAt(2, 500, 900, 'turn'))
    const readElsewhere = see(see(read, sightAt(3, 0, 400, 'jump')), sightAt(3, 400, 800, 'turn'))
    const returned = see(readingState(readElsewhere, { type: 'goBack' }), sightAt(2, 500, 900, 'jump'))
    expect(returned).toMatchObject({ isLooking: false, stoodAt: { section: 2, character: 500 } })

    const onlyLooked = see(readingState(see(opened(), sightAt(3, 0, 400, 'jump')), { type: 'goBack' }), sightAt(2, 0, 500, 'jump'))
    expect(onlyLooked.stoodAt).toBeNull()
  })

  it('stands nowhere that somebody had only looked at, also on the way back to it', () => {
    const read = see(opened(), sightAt(2, 500, 900, 'turn'))
    const index = see(read, sightAt(9, 0, 400, 'jump'))
    const elsewhere = see(see(index, sightAt(3, 0, 400, 'jump')), sightAt(3, 400, 800, 'turn'))
    const back = see(readingState(elsewhere, { type: 'goBack' }), sightAt(9, 0, 400, 'jump'))
    expect(back).toMatchObject({ isLooking: true, stoodAt: { section: 3, character: 400 } })
    expect(see(readingState(back, { type: 'goBack' }), sightAt(2, 500, 900, 'jump'))).toMatchObject({
      isLooking: false, stoodAt: { section: 2, character: 500 },
    })
  })

  it('leaves a way back of its own for each search', () => {
    const step = (state: ReadingState, section: number) => see(readingState(state, { type: 'goToFind' }), sightAt(section, 0, 400, 'jump'))
    const second = step(readingState(step(opened(), 3), { type: 'endFinds' }), 5)
    expect(second.jumps.map(({ held }) => held.section)).toEqual([2, 3])
  })

  it('takes a jump to the pages in sight, a turn and another layout for no jump', () => {
    const state = opened()

    expect(see(state, sightAt(2, 0, 500, 'jump')).jumps).toEqual([])
    expect(see(state, sightAt(2, 500, 900, 'turn')).jumps).toEqual([])
    const relaid = see(state, sightAt(2, 0, 200, 'layout'))
    expect(relaid.jumps).toEqual([])
    expect(relaid.sight?.end.character).toBe(200)
    expect(relaid.stoodAt).toBeNull()
  })
})

describe('the page that holds a place', () => {
  const page = { start: { section: 2, character: 500 }, end: { section: 3, character: 20 } }

  it.each([
    ['its first character', { section: 2, character: 500 }, true],
    ['a character of the next section', { section: 3, character: 19 }, true],
    ['the character behind it', { section: 3, character: 20 }, false],
    ['the character before it', { section: 2, character: 499 }, false],
  ])('knows %s', (_, place, isThere) => {
    expect(holds(page, place)).toBe(isThere)
  })

  it('knows the place of an empty page', () => {
    const empty = { section: 4, character: 0 }

    expect(holds({ start: empty, end: empty }, empty)).toBe(true)
  })
})
