import { describe, expect, it } from 'vitest'
import { aBook, administered } from '../../__tests__/fixtures'
import { bookFieldProblems, bookFields, changedBookFields, type BookFields } from '../book-form'

const stored = administered(aBook({
  authors: ['Nora Ellis', 'Ellis, Jon'],
  series: 'Tides',
  seriesPlace: '2.5',
}), { publisher: 'Harbour House' })

const correction = (changes: Partial<BookFields>) => changedBookFields(stored, { ...bookFields(stored), ...changes })

describe('the form of a book', () => {
  it('holds one name on each line, because a name can have a comma', () => {
    expect(bookFields(stored).authors).toBe('Nora Ellis\nEllis, Jon')
    expect(correction({ authors: 'Ellis, Jon\n\n Mia Ellis ' })).toEqual({ authors: ['Ellis, Jon', 'Mia Ellis'] })
  })

  it('sends only what changed, and nothing for spaces around a text', () => {
    expect(correction({})).toEqual({})
    expect(correction({ title: ' Salt Road ', year: ' 2004' })).toEqual({})
    expect(correction({ year: '1998', subtitle: 'A novel' })).toEqual({ year: 1998, subtitle: 'A novel' })
  })

  it('empties a field with null and a list of names with an empty list', () => {
    expect(correction({ publisher: '', year: '', narrators: '' })).toEqual({ publisher: null, year: null, narrators: [] })
  })

  it('leaves the place to the server when the series goes', () => {
    expect(correction({ seriesPlace: '3' })).toEqual({ seriesPlace: '3' })
    expect(correction({ series: '', seriesPlace: '' })).toEqual({ series: null })
  })

  it('names what the server would refuse', () => {
    const problems = (changes: Partial<BookFields>) => Object.keys(bookFieldProblems({ ...bookFields(stored), ...changes }))

    expect(problems({})).toEqual([])
    expect(problems({ title: ' ', series: '', year: '98' })).toEqual(['title', 'seriesPlace', 'year'])
  })
})
