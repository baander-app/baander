import { describe, expect, it } from 'vitest'
import { paragraphsOf } from '../page-paragraphs'
import { pageText, type PageWord } from '../word-selection'

/** That of an upright page. */
const ASPECT = 0.75

interface Written {
  text: string
  /** The height of its lines. */
  height?: number
  /** Which of its words a search found, as the number of the find. */
  finds?: Record<string, number>
}

/** A page with one paragraph below the other, in lines of five words. */
function written(...paragraphs: Written[]) {
  const words: PageWord[] = []
  let [top, line] = [2000, 0]
  paragraphs.forEach(({ text, height = 100, finds = {} }, block) => {
    text.split(' ').forEach((word, index) => {
      if (index % 5 === 0) {
        line++
        top += height
      }
      words.push({
        text: word.replace('~', ''),
        box: [index % 5 * 1000, top, index % 5 * 1000 + 900, top + height],
        line,
        block,
        continues: word.endsWith('~'),
        match: finds[word.replace('~', '')] ?? null,
      })
    })
    top += height
  })

  return paragraphsOf(pageText(words), ASPECT)
}

const BODY = 'Ghita reads the first page aloud, and the hall is so still that one hears the rope at the quay.'
const headlines = (...paragraphs: Written[]) => written(...paragraphs).map(({ isHeadline }) => isHeadline)

describe('the headlines of a page', () => {
  it('are the short paragraphs in plainly larger letters', () => {
    expect(headlines({ text: 'The harbour reads again', height: 300 }, { text: BODY }, { text: BODY })).toEqual([true, false, false])
  })

  it('are not those that hardly differ, as an introduction or the words of a scan do', () => {
    expect(headlines({ text: 'The harbour reads again', height: 125 }, { text: BODY }, { text: 'A winter of repairs', height: 80 })).toEqual([false, false, false])
  })

  it('are neither the initial of a paragraph nor large letters that run on', () => {
    expect(headlines({ text: 'G', height: 400 }, { text: BODY }, { text: BODY }, { text: `${BODY} ${BODY}`, height: 180 }, { text: `${BODY} ${BODY} ${BODY} ${BODY}` })).toEqual([false, false, false, false, false])
  })

  it('are none on a page whose words are all as large', () => {
    expect(headlines({ text: 'Rye bread', height: 500 }, { text: 'Every morning at the quay', height: 500 })).toEqual([false, false])
  })
})

describe('the words of a paragraph', () => {
  it('close the lines and the divided words', () => {
    expect(written({ text: 'The harbour opens its libra~ ry again' })).toEqual([
      { isHeadline: false, parts: [{ text: 'The harbour opens its library again', match: null }] },
    ])
  })

  it('keep the finds of a search apart, and a phrase together', () => {
    const [{ parts }] = written({ text: 'The harbour library opens the har~ bour', finds: { harbour: 1, library: 1, 'har': 2, bour: 2 } })
    expect(parts).toEqual([
      { text: 'The ', match: null },
      { text: 'harbour library', match: 1 },
      { text: ' opens the ', match: null },
      { text: 'harbour', match: 2 },
    ])
  })
})

/** A line of words on the page: where it begins, and how high and wide it is. */
interface Placed {
  text: string
  at: [left: number, top: number]
  height?: number
  /** That of each word. Without one a letter has half the height of the line. */
  width?: number
  /** The paragraph that it belongs to. Without one it is its own. */
  block?: number
}

function laidOut(...lines: Placed[]): string[] {
  const words = lines.flatMap(({ text, at: [left, top], height = 100, width, block }, line): PageWord[] => {
    const ofLetters = (count: number) => count * height * 0.5 / ASPECT
    let from = left

    return text.split(' ').map(word => {
      const box: PageWord['box'] = [from, top, from + (width ?? ofLetters(word.length)), top + height]
      if (!width) from += ofLetters(word.length + 1)

      return { text: word, box, line, block: block ?? 100 + line, continues: false, match: null }
    })
  })

  return paragraphsOf(pageText(words), ASPECT).map(({ isHeadline, parts }) => (
    (isHeadline ? '# ' : '') + parts.map(({ text }) => text).join('')
  ))
}

/** A paragraph of lines below each other. */
const paragraph = (left: number, top: number, block: number, ...lines: string[]): Placed[] => (
  lines.map((text, row) => ({ text, at: [left, top + row * 120], block }))
)

const LEFT = paragraph(500, 2000, 1, 'Ghita reads the first page aloud.', 'The hall is so still that one', 'hears the rope at the quay.')
const RIGHT = paragraph(5000, 2000, 2, 'Ove kept every letter to the', 'paper in a box of tin, and now', 'they lie open on the table.')

describe('an initial over several lines', () => {
  it('begins the word beside it, wherever the file has it', () => {
    expect(laidOut(
      ...paragraph(700, 2000, 1, 'ver the winter the library had', 'been closed, and now it opens.'),
      ...RIGHT,
      { text: 'O', at: [500, 1990], height: 240 },
    )).toEqual(['Over the winter the library had been closed, and now it opens.', expect.stringMatching(/^Ove kept/)])
  })

  it('keeps its space where it is a word itself and a capital or a number follows', () => {
    const begun = (text: string) => laidOut(
      { text: 'I', at: [500, 1990], height: 240 },
      ...paragraph(700, 2000, 1, text, 'and the hall was full again.'),
      ...RIGHT,
    )[0]
    expect(begun('1926 the library opened')).toMatch(/^I 1926 the library/)
    expect(begun('Aarhus the library opened')).toMatch(/^I Aarhus the library/)
    expect(begun('NDEN the library opened')).toMatch(/^INDEN the library/)
  })

  it('is given back to its word in one line as well', () => {
    const word = (text: string, left: number, top: number, height = 100, line = 0): PageWord => (
      { text, box: [left, top, left + 200, top + height], line, block: 0, continues: false, match: null }
    )
    const words = [word('T', 500, 1990, 240), word('he', 720, 2000), ...['old', 'card', 'still', 'opens', 'it.'].map((text, index) => word(text, 500 + index * 250, 2120, 100, 1))]
    expect(paragraphsOf(pageText(words), ASPECT)[0].parts).toEqual([{ text: 'The old card still opens it.', match: null }])
  })
})

describe('what is around the text of a page', () => {
  const head: Placed = { text: 'Reading / January', at: [500, 400], height: 70 }
  const foot: Placed = { text: '20 | SAMPLE WEEKLY 2027', at: [500, 9700], height: 70 }

  it('leaves the running head and the number of the page out', () => {
    expect(laidOut(head, ...LEFT, foot, ...RIGHT)).toEqual([
      'Ghita reads the first page aloud. The hall is so still that one hears the rope at the quay.',
      'Ove kept every letter to the paper in a box of tin, and now they lie open on the table.',
    ])
  })

  it('leaves nothing of a page that has no more than these', () => {
    expect(laidOut(head, foot)).toEqual([])
  })

  it('keeps a headline at the top, a list, a caption at the foot and the end of a column', () => {
    expect(laidOut({ text: 'The quay', at: [500, 400], height: 300 }, ...LEFT, ...RIGHT)[0]).toBe('# The quay')
    const list = ['Maps', 'Letters', 'Plans', 'Songs'].map((text, index): Placed => ({ text, at: [500 + index * 1500, 400] }))
    expect(laidOut(...list, ...LEFT, ...RIGHT)).toHaveLength(6)
    expect(laidOut(...LEFT, ...RIGHT, { text: 'The old reading room', at: [500, 9700] })).toContain('The old reading room')
    expect(laidOut(...LEFT, ...paragraph(5000, 9300, 2, 'and they lie open on the long', 'table beside the maps.')).at(-1)).toMatch(/table beside the maps\.$/)
  })

  it('puts what reads up the page behind the text, and makes no headline of it', () => {
    expect(laidOut({ text: 'Photo: Ove Sprogøe', at: [9700, 2000], height: 1500, width: 80 }, ...LEFT, ...RIGHT).at(-1)).toBe('Photo: Ove Sprogøe')
  })

  it('gathers letters that are strewn over the page', () => {
    const [q, u, a, y] = [...'QUAY'].map((text, index): Placed => ({ text, at: [800 + index * 2000, 1000 + index * 90], height: 400 }))
    expect(laidOut(q, u, ...LEFT, a, ...RIGHT, y).at(-1)).toBe('Q U A Y')
  })
})

describe('the order of the paragraphs', () => {
  const beginnings = (...lines: Placed[]) => laidOut(...lines).map(text => text.slice(0, 6))

  it('goes down a column before the next one, also where the file has a part of it at its end', () => {
    const below = paragraph(500, 2450, 3, 'The café has rye bread and', 'herring for everybody.')
    const last = paragraph(500, 2750, 4, 'It stays open until nine.')
    expect(beginnings(...LEFT, ...last, ...RIGHT, ...below)).toEqual(['Ghita ', 'The ca', 'It sta', 'Ove ke'])
  })

  it('is that of the file where nothing tells better', () => {
    const quote = paragraph(500, 6000, 3, 'My old card still opens it.')
    expect(beginnings(...RIGHT, ...quote, ...LEFT)).toEqual(['Ove ke', 'My old', 'Ghita '])
  })

  it('has a sentence that goes on in the next column in one piece', () => {
    expect(laidOut(
      ...paragraph(500, 2000, 1, 'Ghita has known the house', 'since it was a'),
      ...paragraph(5000, 2000, 2, 'shed for nets, and she', 'still has her old card.'),
    )).toEqual(['Ghita has known the house since it was a shed for nets, and she still has her old card.'])
  })
})
