import { describe, expect, it } from 'vitest'
import { Book } from '../../src/book.ts'
import type { BookSection } from '../../src/messages.ts'

const text = (number: number, length = 100, linear = true): BookSection => ({
  number,
  length,
  linear,
  fixedSize: null,
  side: null,
})
const picture = (number: number, side: BookSection['side'] = null, width = 600): BookSection => ({
  number,
  length: 1,
  linear: true,
  fixedSize: { width, height: 800 },
  side,
})

const pairsOf = (sections: BookSection[], rightToLeft = false) => (
  new Book(sections, [], rightToLeft).spreads(2).map(spread => spread.map(({ number }) => number))
)

describe('pages with a fixed layout side by side', () => {
  it('leaves the first page alone where the book names no sides', () => {
    expect(pairsOf([1, 2, 3, 4].map(number => picture(number)))).toEqual([[1], [2, 3], [4]])
  })

  it('follows the sides that the book names', () => {
    expect(pairsOf([picture(1, 'left'), picture(2, 'right'), picture(3, 'right'), picture(4, 'left'), picture(5, 'left')]))
      .toEqual([[1, 2], [3], [4], [5]])
  })

  it('puts the first page of a pair at the right in a book from right to left', () => {
    expect(pairsOf([picture(1, 'right'), picture(2, 'left'), picture(3, 'right')], true)).toEqual([[2, 1], [3]])
    expect(pairsOf([1, 2, 3].map(number => picture(number)), true)).toEqual([[1], [3, 2]])
  })

  it('lets a page in the middle and a wide one stand alone', () => {
    expect(pairsOf([picture(1, 'left'), picture(2, 'center'), picture(3), picture(4), picture(5, null, 1200), picture(6)]))
      .toEqual([[1], [2], [3, 4], [5], [6]])
  })

  it('keeps text on sheets of its own', () => {
    expect(pairsOf([text(1), picture(2), picture(3), text(4)])).toEqual([[1], [2, 3], [4]])
  })

  it('leaves out what only a link leads to', () => {
    expect(pairsOf([text(1), text(2, 100, false), text(3)])).toEqual([[1], [3]])
  })
})

describe('the share of the book', () => {
  const book = new Book([text(1, 1), text(2, 299), text(3, 50, false), text(4, 100)], [], false)

  it('counts the characters of the sections that turning leads through', () => {
    expect(book.shareOf({ section: 1, character: 0 })).toBe(0)
    expect(book.shareOf({ section: 2, character: 199 })).toBe(0.5)
    expect(book.shareOf({ section: 3, character: 20 })).toBe(0.75)
    expect(book.shareOf({ section: 4, character: 100 })).toBe(1)
  })

  it('leads back to the same place', () => {
    for (const place of [{ section: 1, character: 0 }, { section: 2, character: 199 }, { section: 4, character: 40 }]) {
      expect(book.placeAt(book.shareOf(place))).toEqual(place)
    }
    expect(book.placeAt(1)).toEqual({ section: 4, character: 99 })
  })
})

describe('the chapter of a place', () => {
  const at = (section: number, character: number) => ({ title: `${section}/${character}`, place: { section, character } })

  it('is the last one that begins before it, and the innermost of several at one place', () => {
    const book = new Book([text(1), text(2), text(3)], [
      at(2, 0),
      { title: 'Without a place', place: null },
      at(2, 0),
      at(3, 40),
      at(2, 50),
    ], false)

    expect(book.chapterAt({ section: 1, character: 80 })).toBeNull()
    expect(book.chapterAt({ section: 2, character: 0 })).toBe(2)
    expect(book.chapterAt({ section: 3, character: 39 })).toBe(4)
    expect(book.chapterAt({ section: 3, character: 40 })).toBe(3)
  })
})
