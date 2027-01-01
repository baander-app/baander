import { readFileSync } from 'node:fs'
import { describe, expect, it } from 'vitest'
import { pageRoom, pagesShown } from '../../src/look.ts'
import type { Look } from '../../src/messages.ts'

const look: Look = {
  flow: 'pages',
  pages: 'fitting',
  size: 18,
  margins: 'normal',
  lines: 'printed',
  paper: 'printed',
  simple: false,
}

describe('the pages of a window', () => {
  it('shows two from 880 px on, unless somebody chooses', () => {
    expect(pagesShown(look, { width: 879, height: 700 })).toBe(1)
    expect(pagesShown(look, { width: 880, height: 700 })).toBe(2)
    expect(pagesShown({ ...look, pages: 'one' }, { width: 1400, height: 700 })).toBe(1)
    expect(pagesShown({ ...look, pages: 'two' }, { width: 500, height: 700 })).toBe(2)
    expect(pagesShown({ ...look, flow: 'scroll' }, { width: 1400, height: 700 })).toBe(1)
  })

  it('keeps lines short in a wide window, by the size of the text', () => {
    const widthOf = (size: number) => {
      const { page, margin } = pageRoom({ ...look, size }, { width: 3000, height: 1400 }, 'text')

      return page.width - 2 * margin.x
    }

    expect(widthOf(18)).toBe(38 * 18)
    expect(widthOf(24)).toBe(38 * 24)
  })

  it('keeps the text clear of bars of 53 px in the windows of phones and larger ones', () => {
    for (const height of [667, 740, 844, 900, 1400]) {
      expect(pageRoom(look, { width: 390, height }, 'text').margin.y).toBeGreaterThanOrEqual(53)
    }
  })

  it('keeps the text clear of a button at the edge, on a page that can spare the room', () => {
    for (const width of [440, 700, 879, 880, 1000, 1400]) {
      expect(pageRoom(look, { width, height: 900 }, 'text').margin.x, `${width} px`).toBeGreaterThanOrEqual(46)
    }
    expect(pageRoom(look, { width: 390, height: 844 }, 'text').margin.x).toBeLessThan(46)
  })

  it('ends the words above the room that an app asks for, except below a picture and in one long page', () => {
    const phone = { width: 390, height: 844 }
    const below = (change: Partial<Look>, kind: 'text' | 'vertical' | 'plate' = 'text') => (
      pageRoom({ ...look, roomBelow: 97, ...change }, phone, kind).margin.below
    )
    expect([below({}), below({ margins: 'narrow' }), below({}, 'vertical')]).toEqual([97, 97, 97])
    expect(below({ roomBelow: 20 })).toBe(64)
    expect(below({ roomBelow: undefined })).toBe(64)
    expect(below({}, 'plate')).toBe(64)
    expect(below({ flow: 'scroll' })).toBe(64)
  })

  it('shows one page of vertical text, whatever is chosen', () => {
    expect(pageRoom({ ...look, pages: 'two' }, { width: 1400, height: 900 }, 'vertical').shown).toBe(1)
  })
})

describe('the inverted paper', () => {
  /** `invert(1)` followed by `hue-rotate(180deg)`, after the filter effects of CSS. */
  const filter = [
    [0.574, -1.43, -0.144, 1],
    [-0.426, -0.43, -0.144, 1],
    [-0.426, -1.43, 0.856, 1],
  ]

  it('is the operation of the design tokens', () => {
    const tokens = JSON.parse(readFileSync(`${import.meta.dirname}/../../../design-tokens/tokens/reader.json`, 'utf8')) as {
      paper: { inverted: { matrix: number[][] } }
    }

    expect(tokens.paper.inverted.matrix).toEqual(filter)
  })
})
