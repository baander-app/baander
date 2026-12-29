import { describe, expect, it } from 'vitest'
import type { IssueDesignation } from '../../api/types'
import { issueFullName, issueLabel } from '../issue-label'

function designation(known: Partial<IssueDesignation> = {}): IssueDesignation {
  return { date: null, week: null, number: null, year: null, ...known }
}

function issue(known: Partial<IssueDesignation> = {}) {
  return {
    publication: { publicId: 'harbour', title: 'Harbour Weekly' },
    designation: designation(known),
  }
}

describe('the name of an issue', () => {
  it.each<[string, Partial<IssueDesignation>, string, string | null]>([
    ['a date', { date: '2026-12-17', year: 2026 }, 'December 17, 2026', null],
    ['a week', { week: 52, year: 2026 }, 'Week 52, 2026', null],
    ['a month', { date: '2027-01', year: 2027 }, 'January 2027', null],
    ['a number of a year', { number: 51, year: 2026 }, 'No. 51, 2026', null],
    ['a running number', { number: 1281 }, 'No. 1281', null],
    ['a week without its year', { week: 7 }, 'Week 7', null],
    ['a date before a number', { date: '2026-12-17', number: 51, year: 2026 }, 'December 17, 2026', 'No. 51'],
    ['a date before a week', { date: '2026-12-17', week: 51, year: 2026 }, 'December 17, 2026', 'Week 51'],
    ['a week before a month', { date: '2026-12', week: 52, year: 2026 }, 'Week 52, 2026', null],
    ['a week before a number', { week: 52, number: 12, year: 2026 }, 'Week 52, 2026', 'No. 12'],
    ['a month before a number', { date: '2027-01', number: 1, year: 2027 }, 'January 2027', 'No. 1'],
  ])('is %s', (_, known, name, caption) => {
    expect(issueLabel(issue(known), 'en-US')).toEqual({ name, caption })
  })

  it('is the title alone when nothing else is known', () => {
    expect(issueLabel(issue(), 'en-US')).toEqual({ name: 'Harbour Weekly', caption: null })
    expect(issueLabel(issue({ year: 2026 }), 'en-US')).toEqual({ name: 'Harbour Weekly', caption: null })
  })

  it('writes dates as the member\'s locale does', () => {
    expect(issueLabel(issue({ date: '2026-12-17' }), 'da-DK').name).toBe('17. december 2026')
    expect(issueLabel(issue({ date: '2027-01' }), 'da-DK').name).toBe('januar 2027')
  })
})

describe('the full name of an issue', () => {
  it('puts the title before the issue', () => {
    expect(issueFullName(issue({ date: '2026-12-17' }), 'en-US')).toBe('Harbour Weekly, December 17, 2026')
  })

  it('says the title once when the issue has no name of its own', () => {
    expect(issueFullName(issue(), 'en-US')).toBe('Harbour Weekly')
  })
})
