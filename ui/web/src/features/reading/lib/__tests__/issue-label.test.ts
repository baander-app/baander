import { describe, expect, it } from 'vitest'
import { aComic, anIssue, details, known } from '../../__tests__/fixtures'
import type { IssueDesignation } from '../../api/types'
import { issueFileName, issueFullName, issueLabel } from '../issue-label'

const issue = (designation: Partial<IssueDesignation> = {}) => anIssue('issue', { designation: known(designation) })
const comic = (designation: Partial<IssueDesignation> = {}) => aComic('comic', designation)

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
  ])('is %s', (_, designation, name, caption) => {
    expect(issueLabel(issue(designation), 'en-US')).toEqual({ name, caption, story: null })
  })

  it('is the title alone when nothing else is known', () => {
    const title = { name: 'Harbour Weekly', caption: null, story: null }
    expect(issueLabel(issue(), 'en-US')).toEqual(title)
    expect(issueLabel(issue({ year: 2026 }), 'en-US')).toEqual(title)
  })

  it('writes dates as the member\'s locale does', () => {
    expect(issueLabel(issue({ date: '2026-12-17' }), 'da-DK').name).toBe('17. december 2026')
    expect(issueLabel(issue({ date: '2027-01' }), 'da-DK').name).toBe('januar 2027')
  })
})

describe('the name of a comic', () => {
  it.each<[string, Partial<IssueDesignation>, string, string | null, 'name' | 'caption' | null]>([
    ['its number and year', { number: 12, year: 2019, date: '2019-03-06' }, 'No. 12, 2019', null, null],
    ['its number, with the story beside it', { number: 12, year: 2019, name: 'The Long Night' }, 'No. 12, 2019', 'The Long Night', 'caption'],
    ['its number alone', { number: 0, name: 'The Long Night' }, 'No. 0', 'The Long Night', 'caption'],
    ['the story without a number', { date: '2019-03-06', year: 2019, name: 'The Long Night' }, 'The Long Night', null, 'name'],
    ['the day without a number and a story', { date: '2019-03-06', year: 2019 }, 'March 6, 2019', null, null],
    ['the month without a number and a story', { date: '2019-03', year: 2019 }, 'March 2019', null, null],
    // The name of a file can hold a week, which says nothing about a comic.
    ['the day beside a week', { date: '2019-03-06', week: 10, year: 2019 }, 'March 6, 2019', null, null],
    ['the month beside a week', { date: '2019-03', week: 10, year: 2019 }, 'March 2019', null, null],
    ['the title beside a week alone', { week: 10, year: 2019 }, 'Sample Tales', null, null],
    ['the title without anything else', { year: 2019 }, 'Sample Tales', null, null],
  ])('is %s', (_, designation, name, caption, story) => {
    expect(issueLabel(comic(designation), 'en-US')).toEqual({ name, caption, story })
  })
})

describe('the full name of an issue', () => {
  it('puts the title before the issue', () => {
    expect(issueFullName(issue({ date: '2026-12-17' }), 'en-US')).toBe('Harbour Weekly, December 17, 2026')
  })

  it('says the title once when the issue has no name of its own', () => {
    expect(issueFullName(issue(), 'en-US')).toBe('Harbour Weekly')
  })

  it('leaves the story out where a comic has a number', () => {
    expect(issueFullName(comic({ number: 12, year: 2019, name: 'The Long Night' }))).toBe('Sample Tales, No. 12, 2019')
    expect(issueFullName(comic({ name: 'The Long Night' }))).toBe('Sample Tales, The Long Night')
  })
})

describe('the name of a saved file', () => {
  it('ends with the kind of the file', () => {
    expect(issueFileName(details(issue({ week: 52, year: 2026 })))).toBe('Harbour Weekly, Week 52, 2026.pdf')
    expect(issueFileName(details(comic({ number: 12, year: 2019 }), { fileType: 'cb7' }))).toBe('Sample Tales, No. 12, 2019.cb7')
  })

  it('is cut where a story is longer than a name of a file can be', () => {
    // 14 bytes of the title leave room for 62 signs of three bytes each.
    expect(issueFileName(details(comic({ name: '夜'.repeat(500) })))).toBe(`Sample Tales, ${'夜'.repeat(62)}.cbz`)
    // Four bytes make one sign here, which is never cut in two.
    expect(issueFileName(details(comic({ name: `a${'🌊'.repeat(100)}` })))).toBe(`Sample Tales, a${'🌊'.repeat(46)}.cbz`)
    expect(issueFileName(details(comic({ name: `${'a'.repeat(185)} long story` })))).toBe(`Sample Tales, ${'a'.repeat(185)}.cbz`)
  })
})
