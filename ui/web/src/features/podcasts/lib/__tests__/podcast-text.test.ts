import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { aFeed } from '../../__tests__/fixtures'
import { broughtListText, feedFacts, refusedText, unansweredText, waitingText } from '../podcast-text'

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

describe('a list from another app', () => {
  it.each([
    [{ found: 1, known: 0, added: 1 }, 'Bånder adds 1 podcast. You need not wait here.'],
    [{ found: 2, known: 0, added: 2 }, 'Bånder adds 2 podcasts, which takes about a minute. You need not wait here.'],
    [{ found: 12, known: 2, added: 10 }, 'Bånder adds 10 podcasts, which takes about a minute. You need not wait here.'],
    [{ found: 11, known: 0, added: 11 }, 'Bånder adds 11 podcasts, which takes about 2 minutes. You need not wait here.'],
    [{ found: 45, known: 3, added: 40 }, 'Bånder adds 40 podcasts, which takes about 4 minutes. You need not wait here.'],
    [{ found: 1, known: 1, added: 0 }, 'Your library has the podcast of this list already.'],
    [{ found: 5, known: 5, added: 0 }, 'Your library has all 5 podcasts of this list already.'],
    [{ found: 5, known: 4, added: 0 }, 'No podcast of this list could be added.'],
  ])('tells what becomes of %o', (list, text) => {
    expect(broughtListText(list)).toBe(text)
  })

  it.each([
    [0, '0 podcasts of your list are still to come.', '0 podcasts of your list could not be added.'],
    [1, '1 podcast of your list is still to come.', '1 podcast of your list could not be added.'],
    [32, '32 podcasts of your list are still to come.', '32 podcasts of your list could not be added.'],
  ])('counts %i in both sentences', (count, waiting, refused) => {
    expect(waitingText(count)).toBe(waiting)
    expect(refusedText(count)).toBe(refused)
  })
})
