import type { IssueState, IssueSummary, Publication, ReadingState } from '../api/types'

const STATE_LABELS: Record<Exclude<IssueState, 'readable'>, string> = {
  damaged: 'Damaged file',
  encrypted: 'Protected by a password',
  unsupported: 'Not readable on this server',
  unavailable: 'File not available',
}

/** Why an issue cannot be read now, or null when it can. */
export function issueProblem(state: IssueState): string | null {
  return state === 'readable' ? null : STATE_LABELS[state]
}

export function isRead({ reading }: Pick<IssueSummary, 'reading'>): boolean {
  return reading.readAt !== null
}

export function isBeingRead(reading: ReadingState): reading is ReadingState & { page: number } {
  return reading.page !== null && reading.readAt === null
}

/** What a button says that opens an issue. "Read" alone stands beside a finished one as what it is. */
export function readLabel(issue: Pick<IssueSummary, 'reading'>): string {
  if (isBeingRead(issue.reading)) return 'Continue'

  return isRead(issue) ? 'Read again' : 'Read'
}

/** Where the member stopped, or null for an issue that is not begun or is read. */
export function readingProgress({ reading, pageCount }: Pick<IssueSummary, 'reading' | 'pageCount'>): string | null {
  if (!isBeingRead(reading)) return null

  return pageCount === null ? `Page ${reading.page}` : `Page ${reading.page} of ${pageCount}`
}

export function issueCountText(count: number): string {
  return `${count} ${count === 1 ? 'issue' : 'issues'}`
}

/** What is asked before all issues of a title are marked as read, and what goes with that, when anything does. */
export function readAllQuestion({ unreadCount, startedCount }: Pick<Publication, 'unreadCount' | 'startedCount'>) {
  const lost = unreadCount === 1 ? 'it' : `${startedCount} of them`

  return {
    question: `Mark ${issueCountText(unreadCount)} as read?`,
    loss: startedCount === 0 ? undefined : `You lose your place in ${lost}.`,
  }
}
