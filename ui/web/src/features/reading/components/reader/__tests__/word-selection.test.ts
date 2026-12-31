import { describe, expect, it } from 'vitest'
import {
  endSelection,
  extendTo,
  findsOf,
  firstWordIn,
  highlightAt,
  moveCursor,
  moveHandle,
  pageText,
  passageLines,
  passageProblem,
  passageText,
  putCursor,
  rangeOf,
  selectFrom,
  wordAt,
  wordNear,
  type Box,
  type CursorKey,
  type PageText,
  type PageWord,
  type WordRange,
  type WordSelection,
} from '../word-selection'

interface SampleLine {
  words: string
  left: number
  top: number
  block: number
  height?: number
}

/**
 * Sets each word 900 wide, with a gap of 100 after it. A word that ends in "~" is divided and goes on in
 * the next one, and "[1:climate]" belongs to the first find.
 */
function sample(...lines: SampleLine[]): PageText {
  return pageText(lines.flatMap(({ words, left, top, block, height = 200 }, line) => (
    words.split(' ').map((written, index): PageWord => {
      const found = /^\[(\d+):(.+)\]$/.exec(written)
      const word = found ? found[2] : written

      return {
        text: word.replace('~', ''),
        box: [left + index * 1000, top, left + index * 1000 + 900, top + height],
        line,
        block,
        continues: word.endsWith('~'),
        match: found ? Number(found[1]) : null,
      }
    })
  )))
}

/** Two columns of an upright page: a paragraph and the first line of another one, and one paragraph beside them. */
const COLUMNS = sample(
  { words: 'The harbour library', left: 1000, top: 1000, block: 0 },
  { words: 'opens again after', left: 1000, top: 1300, block: 0 },
  { words: 'the winter', left: 1000, top: 1600, block: 0 },
  { words: 'Ghita was there', left: 1000, top: 2200, block: 1 },
  { words: 'Ove cut the', left: 5500, top: 1000, block: 2 },
  { words: 'ribbon at noon', left: 5500, top: 1300, block: 2 },
)
const LAST = COLUMNS.words.length - 1
const ASPECT = 210 / 297

const said = (text: PageText, range: WordRange | null) => range && passageText(text, range)
const word = (text: PageText, index: number | null) => index === null ? null : text.words[index].text

describe('the word at a point', () => {
  it('is the one whose box has it, and between two words of a line the nearer one', () => {
    expect(word(COLUMNS, wordAt(COLUMNS, { x: 2400, y: 1100 }))).toBe('harbour')
    expect(word(COLUMNS, wordAt(COLUMNS, { x: 2920, y: 1100 }))).toBe('harbour')
    expect(word(COLUMNS, wordAt(COLUMNS, { x: 2980, y: 1100 }))).toBe('library')
  })

  it('is none beside the lines, between them and on a page without words', () => {
    expect(wordAt(COLUMNS, { x: 900, y: 1100 })).toBeNull()
    expect(wordAt(COLUMNS, { x: 4500, y: 1100 })).toBeNull()
    expect(wordAt(COLUMNS, { x: 2400, y: 1250 })).toBeNull()
    expect(wordAt(pageText([]), { x: 2400, y: 1100 })).toBeNull()
  })

  it('is also the nearest one within the reach of a finger', () => {
    const reach = { x: 150, y: 80 }
    expect(word(COLUMNS, wordAt(COLUMNS, { x: 900, y: 1100 }, reach))).toBe('The')
    expect(word(COLUMNS, wordAt(COLUMNS, { x: 2400, y: 1230 }, reach))).toBe('harbour')
    expect(word(COLUMNS, wordAt(COLUMNS, { x: 2400, y: 1270 }, reach))).toBe('again')
    expect(wordAt(COLUMNS, { x: 800, y: 1100 }, reach)).toBeNull()
    expect(wordAt(COLUMNS, { x: 2400, y: 1950 }, reach)).toBeNull()
  })

  it('stands in the line whose middle is nearest where the boxes of large lines overlap', () => {
    const headline = sample(
      { words: 'The harbour', left: 1000, top: 1000, height: 1000, block: 0 },
      { words: 'reads again', left: 1000, top: 1600, height: 1000, block: 0 },
    )
    expect(word(headline, wordAt(headline, { x: 1400, y: 1750 }))).toBe('The')
    expect(word(headline, wordAt(headline, { x: 1400, y: 1850 }))).toBe('reads')
    expect(word(headline, wordNear(headline, { x: 1400, y: 1750 }, ASPECT))).toBe('The')
    expect(word(headline, wordNear(headline, { x: 1400, y: 1850 }, ASPECT))).toBe('reads')
  })
})

describe('the word nearest to a hand that moves', () => {
  it('stands in the nearest line, also when the hand is beside the text or between two lines', () => {
    expect(word(COLUMNS, wordNear(COLUMNS, { x: 100, y: 1400 }, ASPECT))).toBe('opens')
    expect(word(COLUMNS, wordNear(COLUMNS, { x: 9900, y: 1400 }, ASPECT))).toBe('noon')
    expect(word(COLUMNS, wordNear(COLUMNS, { x: 1200, y: 1280 }, ASPECT))).toBe('opens')
    expect(word(COLUMNS, wordNear(COLUMNS, { x: 1200, y: 9000 }, ASPECT))).toBe('Ghita')
  })

  it('counts the width and the height of the page alike', () => {
    // 650 of the width of an upright page are shorter than 500 of its height.
    const text = sample(
      { words: 'left', left: 1000, top: 1000, block: 0 },
      { words: 'below', left: 2550, top: 1700, block: 1 },
    )
    expect(word(text, wordNear(text, { x: 2550, y: 1200 }, ASPECT))).toBe('left')
    expect(word(text, wordNear(text, { x: 2550, y: 1200 }, 1))).toBe('below')
  })

  it('is none on a page without words', () => {
    expect(wordNear(pageText([]), { x: 100, y: 100 }, ASPECT)).toBeNull()
  })
})

describe('selecting with a hand', () => {
  const between = (first: string, last: string) => {
    const index = (written: string) => COLUMNS.words.findIndex(({ text }) => text === written)

    return rangeOf(extendTo(selectFrom(12, index(first), 'mouse'), index(last)))
  }

  it('takes the words from the first to the last, forwards and backwards', () => {
    expect(said(COLUMNS, between('harbour', 'opens'))).toBe('harbour library opens')
    expect(said(COLUMNS, between('opens', 'harbour'))).toBe('harbour library opens')
    expect(said(COLUMNS, between('library', 'library'))).toBe('library')
  })

  it('goes on through the columns in reading order', () => {
    expect(said(COLUMNS, between('there', 'cut'))).toBe('there\nOve cut')
  })

  it('changes nothing while the hand stays on a word', () => {
    const selection = selectFrom(12, 3, 'finger')
    expect(extendTo(selection, 3)).toBe(selection)
  })

  it('moves either end with its handle, and an end that passes the other one becomes that end', () => {
    const selection = extendTo(selectFrom(12, 2, 'finger'), 5)
    expect(rangeOf(moveHandle(selection, 'end', 7))).toEqual({ first: 2, last: 7 })
    expect(rangeOf(moveHandle(selection, 'start', 0))).toEqual({ first: 0, last: 5 })
    expect(rangeOf(moveHandle(selection, 'start', 8))).toEqual({ first: 5, last: 8 })
    expect(rangeOf(moveHandle(selection, 'end', 1))).toEqual({ first: 1, last: 2 })

    const backwards = extendTo(selectFrom(12, 5, 'finger'), 2)
    expect(rangeOf(moveHandle(backwards, 'end', 7))).toEqual({ first: 2, last: 7 })
  })
})

describe('the text of a passage', () => {
  it('closes lines, begins a new line for each paragraph, and has none after the last word', () => {
    expect(passageText(COLUMNS, { first: 5, last: 10 })).toBe('after the winter\nGhita was there')
  })

  it('has divided words whole, and numbers and names with the hyphen that they keep', () => {
    const divided = sample(
      { words: 'about klima~', left: 1000, top: 1000, block: 0 },
      { words: 'forandring in 2025-~', left: 1000, top: 1300, block: 0 },
      { words: '2026 on nord- og', left: 1000, top: 1600, block: 0 },
    )
    expect(passageText(divided, { first: 0, last: 8 })).toBe('about klimaforandring in 2025-2026 on nord- og')
    expect(passageText(divided, { first: 0, last: 1 })).toBe('about klima')
  })
})

describe('the boxes of a passage', () => {
  it('are one for each line, around the chosen words alone', () => {
    expect(passageLines(COLUMNS, { first: 1, last: 7 })).toEqual([
      [2000, 1000, 3900, 1200],
      [1000, 1300, 3900, 1500],
      [1000, 1600, 2900, 1800],
    ])
  })
})

describe('the limits of a highlight', () => {
  const long = (words: number, letters: number) => pageText(Array.from({ length: words }, (_, index) => ({
    text: 'ø'.repeat(letters),
    box: [0, index, 100, index + 1],
    line: index,
    block: 0,
    continues: false,
    match: null,
  })))

  it('are 4,000 characters, spaces included, and 200 lines', () => {
    expect(passageProblem(long(40, 99), { first: 0, last: 39 })).toBeNull()
    expect(passageProblem(long(41, 99), { first: 0, last: 40 })).toBe('A highlight has at most 4,000 characters. Select less.')
    expect(passageProblem(long(201, 1), { first: 0, last: 199 })).toBeNull()
    expect(passageProblem(long(201, 1), { first: 0, last: 200 })).toBe('A highlight has at most 200 lines. Select less.')
  })
})

describe('the word cursor', () => {
  const SHOWN = [
    { page: 12, text: COLUMNS },
    { page: 13, text: sample({ words: 'Next page', left: 1000, top: 1000, block: 0 }) },
  ]
  const press = (start: WordSelection, ...keys: CursorKey[]) => (
    keys.reduce((at, key) => moveCursor(SHOWN, at, key, false), start)
  )
  const select = (start: WordSelection, ...keys: CursorKey[]) => (
    keys.reduce((at, key) => moveCursor(SHOWN, at, key, true), start)
  )
  const under = ({ page, head }: WordSelection) => word(SHOWN.find(shown => shown.page === page)!.text, head)

  it('begins at the first word in sight, in reading order', () => {
    const whole: Box = [0, 0, 10_000, 10_000]
    expect(word(COLUMNS, firstWordIn(COLUMNS, whole))).toBe('The')
    expect(word(COLUMNS, firstWordIn(COLUMNS, [0, 1350, 10_000, 10_000]))).toBe('opens')
    expect(word(COLUMNS, firstWordIn(COLUMNS, [5000, 0, 10_000, 10_000]))).toBe('Ove')
    expect(firstWordIn(COLUMNS, [0, 5000, 10_000, 10_000])).toBeNull()
  })

  it('goes from word to word through the lines, and to both ends of a line', () => {
    expect(under(press(putCursor(12, 2), 'ArrowRight'))).toBe('opens')
    expect(under(press(putCursor(12, 3), 'ArrowLeft'))).toBe('library')
    expect(under(press(putCursor(12, 4), 'Home'))).toBe('opens')
    expect(under(press(putCursor(12, 4), 'End'))).toBe('after')
  })

  it('goes up and down to the nearest word of the line before and after in reading order', () => {
    expect(under(press(putCursor(12, 1), 'ArrowDown'))).toBe('again')
    expect(under(press(putCursor(12, 5), 'ArrowDown'))).toBe('winter')
    expect(under(press(putCursor(12, 4), 'ArrowUp'))).toBe('harbour')
    // The line after the last one of a column is the first one of the next column.
    expect(under(press(putCursor(12, 10), 'ArrowDown'))).toBe('Ove')
  })

  it('goes on to the other shown page, and stays at the ends of both', () => {
    expect(press(putCursor(12, LAST), 'ArrowRight')).toMatchObject({ page: 13, head: 0 })
    expect(press(putCursor(12, LAST), 'ArrowDown')).toMatchObject({ page: 13, head: 0 })
    expect(press(putCursor(13, 0), 'ArrowLeft')).toMatchObject({ page: 12, head: LAST })
    expect(press(putCursor(12, 0), 'ArrowLeft', 'ArrowUp')).toMatchObject({ page: 12, head: 0 })
    expect(press(putCursor(13, 1), 'ArrowRight', 'ArrowDown')).toMatchObject({ page: 13, head: 1 })
  })

  it('selects from the word that it stood on, forwards and backwards, and never over two pages', () => {
    expect(said(COLUMNS, rangeOf(select(putCursor(12, 1), 'ArrowRight', 'ArrowDown')))).toBe('harbour library opens again after')
    expect(said(COLUMNS, rangeOf(select(putCursor(12, 4), 'ArrowLeft', 'ArrowLeft')))).toBe('library opens again')
    expect(select(putCursor(12, LAST), 'ArrowRight')).toEqual({ page: 12, anchor: LAST, head: LAST, by: 'keys' })
  })

  it('goes on with what a hand selected, and moves away without a selection', () => {
    const byHand = extendTo(selectFrom(12, 1, 'mouse'), 2)
    expect(said(COLUMNS, rangeOf(select(byHand, 'ArrowRight')))).toBe('harbour library opens')
    expect(press(byHand, 'ArrowRight')).toEqual(putCursor(12, 3))
  })

  it('stays when its selection ends, and goes after that; a selection of a hand has none', () => {
    const selected = select(putCursor(12, 1), 'ArrowRight')
    expect(endSelection(selected)).toEqual(putCursor(12, 2))
    expect(endSelection(putCursor(12, 2))).toBeNull()
    expect(endSelection(extendTo(selectFrom(12, 1, 'mouse'), 2))).toBeNull()
  })
})

describe('the finds of a search', () => {
  it('have one box for the words of a phrase in one line, and one for each line that it goes over', () => {
    const text = sample(
      { words: 'On [1:climate] [1:change] and', left: 1000, top: 1000, block: 0 },
      { words: 'climate or [2:climate]', left: 1000, top: 1300, block: 0 },
      { words: '[2:change] again', left: 1000, top: 1600, block: 0 },
    )
    expect(findsOf(text)).toEqual([
      { match: 1, boxes: [[2000, 1000, 3900, 1200]] },
      { match: 2, boxes: [[3000, 1300, 3900, 1500], [1000, 1600, 1900, 1800]] },
    ])
    expect(findsOf(COLUMNS)).toEqual([])
  })
})

describe('the highlight at a point', () => {
  const large = { name: 'large', lines: [[1000, 1000, 3900, 1200], [1000, 1300, 3900, 1500]] as Box[] }
  const small = { name: 'small', lines: [[2000, 1000, 2900, 1200]] as Box[] }

  it('is the smallest of those that lie there, whichever came first', () => {
    expect(highlightAt([large, small], { x: 2400, y: 1100 })).toBe(small)
    expect(highlightAt([small, large], { x: 2400, y: 1100 })).toBe(small)
    expect(highlightAt([large, small], { x: 1400, y: 1100 })).toBe(large)
  })

  it('is none between its lines and beside them', () => {
    expect(highlightAt([large, small], { x: 1400, y: 1250 })).toBeNull()
    expect(highlightAt([large, small], { x: 5000, y: 1100 })).toBeNull()
  })
})
