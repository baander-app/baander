import { describe, expect, it } from 'vitest'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { placeAt, timeAt } from '../services/spoken-item'

const item: SpokenItemResource = {
  publicId: 'spokenItem00000000001', title: 'The Lighthouse Keeper', byline: 'Ada Winter', coverUrl: null, duration: 2130.75,
  files: [
    { publicId: 'part1', start: 0, duration: 600.25 },
    { publicId: 'part2', start: 600.25, duration: 930.5 },
    { publicId: 'part3', start: 1530.75, duration: 600 },
  ],
  chapters: [],
}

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
    const place = placeAt(item, time)
    expect(place.file.publicId).toBe(file)
    expect(place.offset).toBeCloseTo(offset, 9)
    expect(item.files[place.index]).toBe(place.file)
  })

  it('is the time again for each file, and nothing for a file of another book', () => {
    expect(timeAt(item, 'part1', 12.5)).toBe(12.5)
    expect(timeAt(item, 'part3', 12.5)).toBe(1543.25)
    expect(timeAt(item, 'elsewhere', 12.5)).toBeNull()
  })
})
