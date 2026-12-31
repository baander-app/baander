import type { IssueDetail, IssueSummary } from '../api/types'

export type NamedIssue = Pick<IssueSummary, 'kind' | 'designation'> & {
  publication: Pick<IssueSummary['publication'], 'title'>
}

export interface IssueLabel {
  name: string
  /** What else is known of the issue, such as the number of one that is named by its date. */
  caption: string | null
  /** Which of the two is the name of a story, which is a content name and no words of the app. */
  story: 'name' | 'caption' | null
}

/** File systems take 255 bytes, and the name of a story has up to 500 characters of up to four bytes. */
const MAX_FILE_NAME_BYTES = 200

const DAY_LENGTH = 'YYYY-MM-DD'.length

function dayOf(date: string, locale?: string): string {
  return new Intl.DateTimeFormat(locale, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(date))
}

function monthOf(date: string, locale?: string): string {
  return new Intl.DateTimeFormat(locale, { month: 'long', year: 'numeric', timeZone: 'UTC' }).format(new Date(date))
}

/**
 * Names a magazine by the most precise of its day, week, month and number, and a comic by its number,
 * its story or its date. Without any of them the title is the name. Dates follow `locale`, by default
 * the browser's.
 */
export function issueLabel({ kind, publication, designation }: NamedIssue, locale?: string): IssueLabel {
  const { date, year, name: story } = designation
  const week = designation.week === null ? null : `Week ${designation.week}`
  const number = designation.number === null ? null : `No. ${designation.number}`
  const ofYear = (part: string) => year === null ? part : `${part}, ${year}`
  const label = (name: string, caption: string | null = null): IssueLabel => ({ name, caption, story: null })
  const isDay = date?.length === DAY_LENGTH

  if (kind === 'comic') {
    if (number !== null) return { name: ofYear(number), caption: story, story: story === null ? null : 'caption' }
    if (story !== null) return { name: story, caption: null, story: 'name' }

    return label(date === null ? publication.title : isDay ? dayOf(date, locale) : monthOf(date, locale))
  }
  if (date !== null && isDay) return label(dayOf(date, locale), number ?? week)
  if (week !== null) return label(ofYear(week), number)
  if (date !== null) return label(monthOf(date, locale), number)
  if (number !== null) return label(ofYear(number))

  return label(publication.title)
}

/** The title and the issue in one line, for a page title or a screen reader. */
export function issueFullName(issue: NamedIssue, locale?: string): string {
  const { title } = issue.publication
  const { name } = issueLabel(issue, locale)

  return name === title ? title : `${title}, ${name}`
}

/** The beginning of `text` that fits into the bytes, without a part of a character at its end. */
function beginning(text: string, bytes: number): string {
  return text.slice(0, new TextEncoder().encodeInto(text, new Uint8Array(bytes)).read)
}

/** The name under which the original file is saved. */
export function issueFileName(issue: NamedIssue & Pick<IssueDetail, 'fileType'>, locale?: string): string {
  return `${beginning(issueFullName(issue, locale), MAX_FILE_NAME_BYTES).trimEnd()}.${issue.fileType}`
}
