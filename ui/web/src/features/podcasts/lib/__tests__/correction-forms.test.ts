import { describe, expect, it } from 'vitest'
import { administeredEpisode, administeredShow } from '../../__tests__/fixtures'
import {
  changedEpisodeFields,
  changedShowFields,
  episodeFieldProblems,
  episodeFields,
  showFieldProblems,
  showFields,
  type EpisodeFields,
} from '../correction-forms'

describe('the form of a show', () => {
  const stored = administeredShow({ description: 'Two neighbours.' })

  it('sends only what changed, and an emptied field as null', () => {
    expect(changedShowFields(stored, showFields(stored))).toEqual({})
    expect(changedShowFields(stored, { title: ' Harbour Talk ', author: '', description: 'Two neighbours walk.' }))
      .toEqual({ author: null, description: 'Two neighbours walk.' })
    expect(showFieldProblems({ ...showFields(stored), title: ' ' })).toHaveProperty('title')
  })
})

describe('the form of an episode', () => {
  const stored = administeredEpisode({ season: 2, number: 7 })
  const correction = (changes: Partial<EpisodeFields>) => changedEpisodeFields(stored, { ...episodeFields(stored), ...changes })
  const problems = (changes: Partial<EpisodeFields>) => (
    Object.keys(episodeFieldProblems(stored, { ...episodeFields(stored), ...changes }))
  )

  it('sends numbers and the day, and an emptied number as null', () => {
    expect(correction({})).toEqual({})
    expect(correction({ season: '', number: ' 8 ', date: '2026-03-08' })).toEqual({ season: null, number: 8, date: '2026-03-08' })
  })

  it('names what the server would refuse', () => {
    expect(problems({})).toEqual([])
    expect(problems({ title: '', date: '', season: 'two', number: '100000' })).toEqual(['title', 'date', 'season', 'number'])
  })

  it('does not take the time of the file for a date, and lets the other fields be corrected without one', () => {
    const uncertain = administeredEpisode({ dateSource: 'file', publishedOn: '2026-12-01' })
    const fields = episodeFields(uncertain)

    expect(fields.date).toBe('')
    expect(episodeFieldProblems(uncertain, fields)).toEqual({})
    // The very day of the file is a correction too: it makes the date certain.
    expect(changedEpisodeFields(uncertain, { ...fields, date: '2026-12-01' })).toEqual({ date: '2026-12-01' })
  })
})
