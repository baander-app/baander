import { describe, expect, it } from 'vitest'
import { chaptersOf, FINISHED, HOUR, MINUTE, NOT_BEGUN, stoppedAt } from '../../__tests__/fixtures'
import { chapterOfPosition, leftText, lengthText } from '../listening'

describe('the length of a book', () => {
  it.each([
    [9 * HOUR + 42 * MINUTE, '9 h 42 min'],
    [30 * HOUR, '30 h'],
    [42 * MINUTE, '42 min'],
    // 59 minutes and 40 seconds are nearer to an hour than to 59 minutes.
    [HOUR - 20_000, '1 h'],
    [12_000, '1 min'],
  ])('of %i ms is %s', (milliseconds, text) => {
    expect(lengthText(milliseconds)).toBe(text)
  })

  it('tells what is left of a book that is started, and of no other', () => {
    const durationMs = 9 * HOUR + 42 * MINUTE
    expect(leftText({ durationMs, listening: stoppedAt(4 * HOUR) })).toBe('5 h 42 min left')
    expect(leftText({ durationMs, listening: NOT_BEGUN })).toBeNull()
    expect(leftText({ durationMs, listening: FINISHED })).toBeNull()
  })

  it('is not told where nobody knows it', () => {
    expect(lengthText(null)).toBeNull()
    expect(leftText({ durationMs: null, listening: stoppedAt(18 * MINUTE) })).toBeNull()
  })
})

describe('the chapter that a member stopped in', () => {
  const chapters = chaptersOf(3, 10 * MINUTE)

  it('is the last one that begins before the place', () => {
    expect(chapterOfPosition(chapters, stoppedAt(0))).toBe(0)
    expect(chapterOfPosition(chapters, stoppedAt(10 * MINUTE))).toBe(1)
    expect(chapterOfPosition(chapters, stoppedAt(29 * MINUTE))).toBe(2)
  })

  it('is the first one for a place before the first chapter begins', () => {
    const late = chapters.map(chapter => ({ ...chapter, startMs: chapter.startMs + 5_000 }))

    expect(chapterOfPosition(late, stoppedAt(1_000))).toBe(0)
  })

  it('is none for a book that is not started or has no chapters', () => {
    expect(chapterOfPosition(chapters, NOT_BEGUN)).toBeNull()
    expect(chapterOfPosition(chapters, FINISHED)).toBeNull()
    expect(chapterOfPosition([], stoppedAt(1_000))).toBeNull()
  })
})
