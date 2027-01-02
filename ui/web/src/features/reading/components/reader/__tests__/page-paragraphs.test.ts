import { describe, expect, it } from 'vitest'
import { paragraphsOf } from '../page-paragraphs'
import { pageText, type PageWord } from '../word-selection'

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
  let [top, line] = [0, 0]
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

  return paragraphsOf(pageText(words))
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
