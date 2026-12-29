import type { IssueSummary } from '../api/types'

export type NamedIssue = Pick<IssueSummary, 'publication' | 'designation'>

export interface IssueLabel {
  name: string
  /** What else is known of the issue, such as the number of one that is named by its date. */
  caption: string | null
}

const DAY_LENGTH = 'YYYY-MM-DD'.length

function dayOf(date: string, locale?: string): string {
  return new Intl.DateTimeFormat(locale, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(date))
}

function monthOf(date: string, locale?: string): string {
  return new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(date))
}

/**
 * Names an issue by the most precise of its day, week, month and number, and by its title when none
 * is known. Dates follow `locale`, by default the browser's.
 */
export function issueLabel({ publication, designation }: NamedIssue, locale?: string): IssueLabel {
  const { date, year } = designation
  const week = designation.week === null ? null : `Week ${designation.week}`
  const number = designation.number === null ? null : `No. ${designation.number}`
  const ofYear = (part: string) => year === null ? part : `${part}, ${year}`

  if (date !== null && date.length === DAY_LENGTH) return { name: dayOf(date, locale), caption: number ?? week }
  if (week !== null) return { name: ofYear(week), caption: number }
  if (date !== null) return { name: monthOf(date, locale), caption: number }
  if (number !== null) return { name: ofYear(number), caption: null }

  return { name: publication.title, caption: null }
}

/** The title and the issue in one line, for a page title, a file name or a screen reader. */
export function issueFullName(issue: NamedIssue, locale?: string): string {
  const { title } = issue.publication
  const { name } = issueLabel(issue, locale)

  return name === title ? title : `${title}, ${name}`
}
