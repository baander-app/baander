import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { aFeed } from '../../__tests__/fixtures'
import { feedFacts, unansweredText } from '../podcast-text'

beforeEach(() => vi.useFakeTimers({ now: new Date(2026, 11, 30, 12) }))
afterEach(() => vi.useRealTimers())

describe('since when a feed has not answered', () => {
  it.each([
    ['en-GB', new Date(2026, 11, 24, 9), 'Not reached since 24 December'],
    ['da-DK', new Date(2026, 11, 24, 9), 'Not reached since 24. december'],
    ['en-GB', new Date(2025, 11, 24, 9), 'Not reached since 24 December 2025'],
  ])('is a day in the format of %s, with the year of another one', (locale, since, text) => {
    expect(unansweredText(since.toISOString(), locale)).toBe(text)
  })
})

describe('the state of a feed', () => {
  it('has a sentence for each reading while the feed answers', () => {
    expect(feedFacts(aFeed())).toEqual([
      expect.stringMatching(/^Read last on .+\.$/),
      expect.stringMatching(/^Read next on .+\.$/),
    ])
  })

  it('says of one that its publisher took away that it is read no more', () => {
    expect(feedFacts(aFeed({ readAt: null, nextReadAt: null, failingSince: '2026-12-24T05:00:00Z', failure: 'gone' }))).toEqual([
      'Not read yet.',
      'Not read any more, unless somebody scans the library.',
      expect.stringMatching(/^Fails since .+\.$/),
      'The publisher took this podcast away.',
    ])
  })
})
