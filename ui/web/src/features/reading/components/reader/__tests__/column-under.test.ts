import { describe, expect, it } from 'vitest'
import { columnUnder } from '../column-under'
import { pageText, type PageWord } from '../word-selection'

interface Paragraph {
  left: number
  right: number
  top: number
  /** How many lines of two words it has. */
  lines: number
  /** Where the last line ends. */
  lastRight?: number
}

const LINE = 150

/** A page of paragraphs, each line of which reaches from side to side. */
function page(...paragraphs: Paragraph[]) {
  let line = 0
  const words = paragraphs.flatMap(({ left, right, top, lines, lastRight = right }, block) => (
    Array.from({ length: lines }, (_, row): PageWord[] => {
      line++
      const end = row === lines - 1 ? lastRight : right
      const middle = (left + end) / 2
      const common = { line, block, continues: false, match: null }

      return [
        { ...common, text: 'harbour', box: [left, top + row * LINE, middle - 20, top + row * LINE + 100] },
        { ...common, text: 'library', box: [middle + 20, top + row * LINE, end, top + row * LINE + 100] },
      ]
    }).flat()
  ))

  return pageText(words)
}

const [FIRST, SECOND, THIRD] = [[600, 3200], [3600, 6200], [6600, 9200]].map(([left, right]) => ({ left, right }))
const HEADLINE = { left: 600, right: 9200, top: 500, lines: 1 }
const COLUMNS = page(
  HEADLINE,
  { ...FIRST, top: 1500, lines: 10 },
  // Indented, with ragged lines.
  { left: 750, right: 3100, top: 3200, lines: 8, lastRight: 1500 },
  { ...SECOND, top: 1500, lines: 12 },
  { left: 3600, right: 4600, top: 3600, lines: 1 },
  { ...SECOND, top: 3900, lines: 6 },
  { ...THIRD, top: 1500, lines: 20 },
)

describe('the column under a finger', () => {
  it('is as wide as its paragraphs, whichever of them the finger is on', () => {
    expect(columnUnder(COLUMNS, { x: 1000, y: 1550 })).toMatchObject(FIRST)
    expect(columnUnder(COLUMNS, { x: 1000, y: 3250 })).toMatchObject(FIRST)
    expect(columnUnder(COLUMNS, { x: 4000, y: 2150 })).toEqual({ ...SECOND, line: 2150, lineHeight: 100 })
    expect(columnUnder(COLUMNS, { x: 9000, y: 4000 })).toMatchObject(THIRD)
  })

  it('is told by the next wider paragraph under a heading of one line', () => {
    expect(columnUnder(COLUMNS, { x: 4000, y: 3650 })).toMatchObject(SECOND)
  })

  it('does not reach into the others below a headline that stands over all of them', () => {
    expect(columnUnder(COLUMNS, { x: 1000, y: 550 })).toMatchObject({ left: 600, right: 9200 })
    expect(columnUnder(COLUMNS, { x: 700, y: 1550 })).toMatchObject(FIRST)
  })

  it('is missing beside all words', () => {
    expect(columnUnder(COLUMNS, { x: 1000, y: 8000 })).toBeNull()
    expect(columnUnder(pageText([]), { x: 1000, y: 1550 })).toBeNull()
  })
})
