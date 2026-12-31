import { describe, expect, it } from 'vitest'
import { aBook, detailsOf } from '../../__tests__/fixtures'
import { minutesLeft, minutesText, namedPlace, orderOf } from '../book-order'

const BOOK = detailsOf(aBook('book'))
const ORDER = orderOf(BOOK)
const upTo = (section: number, character: number) => ORDER.shareOf({ section, character })

describe('the name of a place', () => {
  it('has the chapter that the place lies in and the share of the book before it', () => {
    expect(namedPlace(ORDER, { section: 3, character: 0 })).toEqual({ chapter: 'The Harbour', progress: 2801 / 8401 })
  })

  it('has no chapter before the first one', () => {
    expect(namedPlace(ORDER, { section: 1, character: 0 })).toEqual({ chapter: null, progress: 0 })
  })
})

describe('the time that is left in a chapter', () => {
  it('counts from the last word in sight to the next chapter that is a place', () => {
    expect(minutesLeft(BOOK, ORDER, 0, upTo(2, 1400))).toBeCloseTo(1)
  })

  it('counts to the end of the book in the last chapter', () => {
    expect(minutesLeft(BOOK, ORDER, 2, upTo(3, 0))).toBeCloseTo(4)
  })

  it.each(['ja', 'zh-Hant', 'ko'])('reads %s by fewer characters a minute', language => {
    expect(minutesLeft({ ...BOOK, language }, ORDER, 2, upTo(3, 600))).toBeCloseTo(10)
  })

  it('says nothing at the end of a chapter and before the first one', () => {
    expect(minutesLeft(BOOK, ORDER, 0, upTo(3, 0))).toBeNull()
    expect(minutesLeft(BOOK, ORDER, null, 0)).toBeNull()
  })

  it('follows the text where the contents do not', () => {
    const chapters = BOOK.chapters.toReversed()

    expect(minutesLeft(BOOK, orderOf({ ...BOOK, chapters }), 2, upTo(2, 0))).toBeCloseTo(2)
  })

  it.each([
    [0.4, 'Less than a minute left in this chapter'],
    [1.2, '1 minute left in this chapter'],
    [11.6, '12 minutes left in this chapter'],
  ])('puts %d minutes into words', (minutes, text) => {
    expect(minutesText(minutes)).toBe(text)
  })
})
