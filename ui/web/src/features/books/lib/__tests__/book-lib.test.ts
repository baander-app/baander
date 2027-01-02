import { describe, expect, it } from 'vitest'
import { SectionText } from '../../../../../../book-view/src/index.ts'
import { aBook, aBookmark, aHighlight } from '../../__tests__/fixtures'
import { soughtParts } from '../book-finds'
import { bookFieldProblems, bookFields, changedBookFields } from '../book-form'
import { bookMarkName, placeName, restoring, withBookMarkChange } from '../book-marks'
import { percent } from '../book-state'
import { bookFileName } from '../book-text'
import { firstWords } from '../first-words'
import { outsideAddress } from '../outside-address'

describe('a share in percent', () => {
  it.each([[0, '0'], [0.29, '29'], [0.3899, '38'], [0.9999, '99'], [1, '100']])('writes %d as %s', (share, number) => {
    expect(percent(share)).toBe(`${number}\u00a0%`)
  })
})

describe('the parts of a text that a find marks', () => {
  /** The places of words in a text, as the server answers them. */
  const placesOf = (text: string, words: readonly string[]) => (
    [...text.matchAll(new RegExp(`\\b(?:${words.join('|')})\\b`, 'gi'))].map(({ 0: word, index }): [number, number] => [index, index + word.length])
  )
  const marked = (text: string, query: string, words: readonly string[]) => (
    soughtParts(placesOf(text, words), query).map(([start, end]) => text.slice(start, end))
  )

  it('are the whole phrase, and not the same small words beside it', () => {
    const text = 'the end of the road, and then the lamp of the harbour master by the door of the inn'

    expect(marked(text, 'the lamp of the harbour', ['the', 'lamp', 'of', 'harbour'])).toEqual(['the lamp of the harbour'])
    expect(marked('He said: the lamp, of the harbour', 'the lamp of the harbour', ['the', 'lamp', 'of', 'harbour'])).toEqual(['the lamp, of the harbour'])
  })

  it('are all words of a find that does not hold them as a phrase', () => {
    expect(marked('the lamp stood dark over the old harbour', 'harbour lamp', ['harbour', 'lamp'])).toEqual(['lamp', 'harbour'])
    expect(marked('the lamp, the lamp!', 'lamp', ['lamp'])).toEqual(['lamp', 'lamp'])
    // The server has the words in quotation marks as one.
    expect(soughtParts([[10, 30], [32, 52]], '“the lamp of the harbour”')).toEqual([[10, 30], [32, 52]])
  })
})

describe('the first words at a place', () => {
  const textOf = (body: string) => new SectionText(
    new DOMParser().parseFromString(`<html xmlns="http://www.w3.org/1999/xhtml"><body>${body}</body></html>`, 'application/xhtml+xml').body,
  )

  it('end with a whole word, and leave the heading out that the list names already', () => {
    const text = textOf(`<h1>The Lamp</h1><p>It was <img src="r/1.png" alt="a star"/> dark. ${'The keeper had written. '.repeat(20)}</p>`)

    expect(firstWords(text, 0, 'The Lamp')).toMatch(/^It was dark\. The keeper had .*[a-z.]…$/)
    expect(firstWords(text, 0, 'The Lamp').length).toBeLessThan(92)
    expect(firstWords(text, 0, null)).toMatch(/^The Lamp It was dark\./)
    expect(firstWords(text, text.length - 24, 'The Lamp')).toBe('The keeper had written.')
  })

  it('end anywhere in a script without spaces', () => {
    expect(firstWords(textOf(`<p>${'雪'.repeat(200)}</p>`), 10, null)).toBe(`${'雪'.repeat(90)}…`)
  })
})

describe('the names of marks', () => {
  it('have the chapter and the share, and the share alone before the first chapter', () => {
    expect(placeName(aBookmark(2, 0, { progress: 0.38 }))).toBe('The Road North, 38\u00a0%')
    expect(bookMarkName(aBookmark(2, 0, { progress: 0.38 }))).toBe('bookmark in The Road North, 38\u00a0%')
    expect(bookMarkName(aHighlight(1, 0, 4, { chapter: null, progress: 0 }))).toBe('highlight at 0\u00a0%')
  })
})

describe('changes of the marks', () => {
  const marks = [aBookmark(2, 100, { note: 'Ask Ove' }), aHighlight(3, 5, 30)]
  const at = { chapter: 'The Road North', progress: 0.05 }

  it('put a new bookmark in the order of the book', () => {
    const changed = withBookMarkChange(marks, { action: 'bookmark', key: 'new', place: { section: 2, character: 7 }, at })

    expect(changed.map(({ publicId }) => publicId)).toEqual(['new', 'bookmark-2-100', 'highlight-3-5'])
    expect(changed[0]).toMatchObject({ ...at, note: null, end: null })
  })

  it('keep the note of a bookmark that is set again at its place', () => {
    const changed = withBookMarkChange(marks, { action: 'bookmark', key: 'new', place: { section: 2, character: 100 }, at })

    expect(changed).toHaveLength(2)
    expect(changed[0]).toMatchObject({ publicId: 'bookmark-2-100', note: 'Ask Ove' })
  })

  it('bring a removed mark back with its words, color and note', () => {
    const highlight = aHighlight(3, 5, 30, { color: 'pink', note: 'Twice' })
    const [back] = withBookMarkChange([], restoring(highlight))

    expect(back).toMatchObject({ section: 3, start: 5, end: 30, text: highlight.text, color: 'pink', note: 'Twice' })
    expect(withBookMarkChange([], restoring(marks[0]))[0]).toMatchObject({ kind: 'bookmark', start: 100, note: 'Ask Ove' })
  })
})

describe('a correction', () => {
  const book = aBook('book', { series: 'Kysten', seriesNumber: '1' })

  it('sends the changed fields alone, and an emptied one as empty', () => {
    const fields = { ...bookFields(book), authors: 'Ghita Nørby\n Ove Sprogøe \n', seriesNumber: '' }

    expect(changedBookFields(book, fields)).toEqual({ authors: ['Ghita Nørby', 'Ove Sprogøe'], seriesNumber: null })
    expect(changedBookFields(book, bookFields(book))).toEqual({})
  })

  it('leaves the number to the server when its series goes', () => {
    expect(changedBookFields(book, { ...bookFields(book), series: '' })).toEqual({ series: null })
  })

  it('needs a title, and a series for a number', () => {
    expect(Object.keys(bookFieldProblems({ title: ' ', authors: '', series: '', seriesNumber: '2' }))).toEqual(['title', 'seriesNumber'])
  })
})

describe('an address out of a book', () => {
  it('is opened on the web and in mail', () => {
    expect(outsideAddress('https://books.baander.app/fyr?side=2')).toEqual({
      name: 'books.baander.app',
      href: 'https://books.baander.app/fyr?side=2',
    })
    expect(outsideAddress('mailto:ghita@baander.app')?.name).toBe('ghita@baander.app')
  })

  it.each(['javascript:alert(1)', 'data:text/html,x', 'file:///etc/passwd', 'fyr.html', ''])('is refused as %j', address => {
    expect(outsideAddress(address)).toBeNull()
  })
})

describe('the name of the saved file', () => {
  it('has the first author and the title, within what file systems take', () => {
    expect(bookFileName(aBook('book'))).toBe('Ghita Nørby - Fyrmesteren.epub')
    const name = bookFileName(aBook('book', { title: '本'.repeat(300), authors: [] }))
    expect(new TextEncoder().encode(name).length).toBeLessThanOrEqual(205)
    expect(name).toMatch(/^本+\.epub$/)
  })
})
