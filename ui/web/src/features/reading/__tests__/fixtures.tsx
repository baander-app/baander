import type {
  Highlight,
  IssueDesignation,
  IssueDetail,
  IssueSummary,
  PageMark,
  Publication,
  ReadingState,
} from '../api/types'

export { pageOf, refusedWith, renderAt } from '../../../../tests/pages'

export const NOT_BEGUN: ReadingState = { page: null, readAt: null, updatedAt: null }
export const READ: ReadingState = { page: null, readAt: '2026-12-20T10:00:00Z', updatedAt: '2026-12-20T10:00:00Z' }

export function begun(page: number): ReadingState {
  return { page, readAt: null, updatedAt: '2026-12-20T10:00:00Z' }
}

/** What is known of an issue, and null for all else. */
export function known(designation: Partial<IssueDesignation> = {}): IssueDesignation {
  return { date: null, week: null, number: null, year: null, name: null, ...designation }
}

export function anIssue(publicId: string, changes: Partial<IssueSummary> = {}): IssueSummary {
  return {
    publicId,
    publication: { publicId: 'harbour', title: 'Harbour Weekly', rightToLeft: false, language: null },
    kind: 'magazine',
    designation: known(),
    pageCount: 64,
    coverUrl: null,
    state: 'readable',
    reading: NOT_BEGUN,
    libraryPublicId: 'newsstand',
    ...changes,
  }
}

export function anIssueOf(date: string, changes: Partial<IssueSummary> = {}): IssueSummary {
  return anIssue(date, {
    designation: known({ date, year: Number(date.slice(0, 4)) }),
    ...changes,
  })
}

export function aComic(publicId: string, designation: Partial<IssueDesignation>, changes: Partial<IssueSummary> = {}): IssueSummary {
  return anIssue(publicId, {
    publication: { publicId: 'tales', title: 'Sample Tales', rightToLeft: false, language: null },
    kind: 'comic',
    designation: known(designation),
    pageCount: 24,
    ...changes,
  })
}

export function details(issue: IssueSummary, changes: Partial<IssueDetail> = {}): IssueDetail {
  return {
    ...issue,
    pageSizes: [],
    hasText: false,
    fileType: issue.kind === 'comic' ? 'cbz' : 'pdf',
    canDownload: false,
    previous: null,
    next: null,
    ...changes,
  }
}

export function aPublication(changes: Partial<Publication> = {}): Publication {
  return {
    publicId: 'harbour',
    title: 'Harbour Weekly',
    rightToLeft: false,
    language: null,
    libraryPublicId: 'newsstand',
    issueCount: 2,
    unreadCount: 2,
    startedCount: 0,
    loved: false,
    latestIssue: anIssueOf('2026-12-17'),
    ...changes,
  }
}

export function aBookmark(page: number, note: string | null = null): PageMark {
  return {
    publicId: `bookmark-${page}`,
    kind: 'bookmark',
    page,
    note,
    text: null,
    color: null,
    lines: null,
    createdAt: '2026-12-20T10:00:00Z',
    updatedAt: '2026-12-20T10:00:00Z',
  }
}

export function aHighlight(page: number, changes: Partial<Highlight> = {}): Highlight {
  return {
    ...aBookmark(page),
    publicId: `highlight-${page}`,
    kind: 'highlight',
    text: 'The harbour library',
    color: 'yellow',
    lines: [[1000, 5000, 6000, 5200]],
    ...changes,
  }
}

/** The name an issue of `date` has in the locale of the test run. */
export function dayName(date: string): string {
  return new Intl.DateTimeFormat(undefined, { dateStyle: 'long', timeZone: 'UTC' }).format(new Date(date))
}
