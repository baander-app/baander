import { describe, expect, it } from 'vitest'
import { chapterAt, nextChapterStart, placeAt, previousChapterStart, timeAfterPause, timeAt } from '../services/spoken-item'
import { spokenItem } from './spoken-item-fixture'

const book = spokenItem([600.25, 930.5, 600])

describe('the place of a time in a book', () => {
  it.each([
    ['the beginning', 0, 'part1', 0],
    ['a time in the first file', 599.75, 'part1', 599.75],
    ['the end of a file, which is the beginning of the next', 600.25, 'part2', 0],
    ['a time in a later file', 1000.25, 'part2', 400],
    ['the end of the last but one', 1530.75, 'part3', 0],
    ['the end of the book', 2130.75, 'part3', 600],
    ['a time past the end', 9000, 'part3', 600],
    ['a time before the beginning', -5, 'part1', 0],
  ])('%s', (_, time, file, offset) => {
    const place = placeAt(book, time)
    expect(place.file.publicId).toBe(file)
    expect(place.offset).toBeCloseTo(offset, 9)
    expect(book.files[place.index]).toBe(place.file)
  })

  it('is the time again for each file, and nothing for a file of another book', () => {
    expect(timeAt(book, 'part1', 12.5)).toBe(12.5)
    expect(timeAt(book, 'part3', 12.5)).toBe(1543.25)
    expect(timeAt(book, 'elsewhere', 12.5)).toBeNull()
  })
})

describe('the chapter around a time', () => {
  const chapters = spokenItem([600, 600], [
    { title: 'The harbour', start: 5, end: 300 },
    { title: null, start: 300, end: 700 },
    { title: 'Low tide', start: 720, end: 1190 },
  ])

  it('covers the item without a hole, from its beginning to its end', () => {
    expect(chapterAt(chapters, 0)).toEqual({ index: 0, title: 'The harbour', start: 0, end: 300 })
    expect(chapterAt(chapters, 300)).toEqual({ index: 1, title: null, start: 300, end: 720 })
    expect(chapterAt(chapters, 710)).toEqual({ index: 1, title: null, start: 300, end: 720 })
    expect(chapterAt(chapters, 1200)).toEqual({ index: 2, title: 'Low tide', start: 720, end: 1200 })
  })

  it('is the whole item when that has no chapters', () => {
    expect(chapterAt(spokenItem([600, 600]), 700)).toEqual({ index: 0, title: null, start: 0, end: 1200 })
  })

  it('leads to the one before, or to its own beginning once it has played', () => {
    expect(previousChapterStart(chapters, 302)).toBe(0)
    expect(previousChapterStart(chapters, 304)).toBe(300)
    expect(previousChapterStart(chapters, 2)).toBe(0)
  })

  it('leads to the next one, and nowhere from the last one', () => {
    expect(nextChapterStart(chapters, 10)).toBe(300)
    expect(nextChapterStart(chapters, 800)).toBeNull()
    expect(nextChapterStart(spokenItem([600, 600]), 10)).toBeNull()
  })
})

describe('going back after a pause', () => {
  it.each([
    [30_000, 0],
    [60_000, 3],
    [3_599_000, 3],
    [2 * 3_600_000, 10],
    [86_400_000, 20],
  ])('goes back as far as %d ms ask for', (pausedMs, seconds) => {
    expect(timeAfterPause(100, pausedMs)).toBe(100 - seconds)
  })

  it('does not go back across the beginning', () => {
    expect(timeAfterPause(4, 2 * 3_600_000)).toBe(0)
  })
})
