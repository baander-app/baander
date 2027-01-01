import { describe, expect, it } from 'vitest'
import { administeredEpisode, anEpisode } from '../../__tests__/fixtures'
import { bySeason, dateDoubt, dateText, placeText } from '../episode-text'

describe('the date of an episode', () => {
  it('is its day, whatever the time zone of the browser, and the year where nothing tells the day', () => {
    expect(dateText(anEpisode({ publishedOn: '2026-03-01' }), 'medium', 'en-GB')).toBe('1 Mar 2026')
    expect(dateText(anEpisode({ publishedOn: '2026-03-01' }), 'long', 'da')).toBe('1. marts 2026')
    expect(dateText(anEpisode({ publishedOn: null, year: 2019 }))).toBe('2019')
  })

  it('is doubted where only the file or a year tells it', () => {
    expect(dateDoubt(administeredEpisode({ dateSource: 'file' }))).toMatch(/^Uncertain date/)
    expect(dateDoubt(administeredEpisode({ dateSource: 'seen' }))).toMatch(/^Uncertain date: the feed states none/)
    expect(dateDoubt(administeredEpisode({ dateSource: 'year', year: 2019 }))).toBe('Only the year 2019 is known.')
    expect(dateDoubt(administeredEpisode({ dateSource: 'corrected' }))).toBeNull()
  })
})

it('names the place of an episode as far as it is numbered', () => {
  expect(placeText({ season: 2, number: 7 })).toBe('Season 2, episode 7')
  expect(placeText({ season: 2, number: null })).toBe('Season 2')
  expect(placeText({ season: null, number: 0 })).toBe('Episode 0')
  expect(placeText({ season: null, number: null })).toBeNull()
})

describe('the seasons of a list', () => {
  const seasonsOf = (...seasons: (number | null)[]) => bySeason(
    seasons.map((season, index) => anEpisode({ publicId: String(index), season })),
  ).map(({ season, episodes }) => [season, episodes.map(({ publicId }) => publicId).join('')])

  it('part it where the season changes, and leave a trailer in its place', () => {
    expect(seasonsOf(3, null, 3, 2, 2)).toEqual([[3, '012'], [2, '34']])
    expect(seasonsOf(null, 1, 1)).toEqual([[null, '0'], [1, '12']])
  })

  it('are none in a show without them', () => {
    expect(seasonsOf(null, null)).toEqual([[null, '01']])
    expect(seasonsOf()).toEqual([])
  })
})
