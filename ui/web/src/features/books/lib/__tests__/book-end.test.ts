import { describe, expect, it } from 'vitest'
import { aBook, detailsOf } from '../../__tests__/fixtures'
import { isPlaceToRead, isReadAt } from '../book-end'

const at = (section: number, character: number) => ({ section, character })
/** A cover, two chapters of 2,800 and 5,600 characters, and notes that a link alone leads to. */
const book = detailsOf(aBook('book-1'))
const withLicence = { ...book, backMatter: at(3, 4000) }

describe('a book', () => {
  it('is read on its last page when nothing is named as its end', () => {
    expect(isReadAt(book, at(3, 5599))).toBe(false)
    expect(isReadAt(book, at(3, 5600))).toBe(true)
  })

  it('is read on the last page of its text, in front of its back matter', () => {
    expect(isReadAt(withLicence, at(3, 3999))).toBe(false)
    expect(isReadAt(withLicence, at(3, 4000))).toBe(true)
  })

  it('is read at the end of the section before its back matter, whatever a link alone leads to between them', () => {
    const notes = { ...book.sections[3], length: 300 }
    const [cover, story, licence] = book.sections
    const withNotes = { ...book, sections: [cover, story, notes, licence], backMatter: at(4, 0) }

    expect(isReadAt(withNotes, at(2, 2799))).toBe(false)
    expect(isReadAt(withNotes, at(2, 2800))).toBe(true)
  })

  it('is not read at notes that a link alone leads to, also when they are named as the end', () => {
    expect(isReadAt(book, at(4, 300))).toBe(false)
    expect(isReadAt({ ...book, backMatter: at(4, 0) }, at(3, 5600))).toBe(true)
  })

  it('takes empty documents behind the last words for nothing', () => {
    const empty = { ...book.sections[0], length: 0 }

    expect(isReadAt({ ...book, sections: [...book.sections.slice(0, 3), empty] }, at(3, 5600))).toBe(true)
  })
})

it('has places to read before its end and not in its notes', () => {
  expect(isPlaceToRead(book, { start: at(3, 0), end: at(3, 900) })).toBe(true)
  expect(isPlaceToRead(withLicence, { start: at(3, 3900), end: at(3, 4800) })).toBe(false)
  expect(isPlaceToRead(book, { start: at(4, 0), end: at(4, 300) })).toBe(false)
})
