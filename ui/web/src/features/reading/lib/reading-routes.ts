import type { Publication } from '../api/types'

export const READING_HOME = '/reading'
export const PUBLICATIONS_ROUTE = '/reading/publications'
export const BOOKMARKS_ROUTE = '/reading/bookmarks'

export function issueRoute(issueId: string): string {
  return `/reading/issues/${encodeURIComponent(issueId)}`
}

const READER = /^\/reading\/(?:issues\/[^/]+|books\/[^/]+\/read)$/

/** Whether an issue or a book is open at a path of the application. */
export function isReaderPath(pathname: string): boolean {
  return READER.test(pathname)
}

interface PlaceInIssue {
  page: number
  /** Words whose finds are marked on the pages. */
  words?: string
  /** A highlight that is brought into sight. */
  markId?: string
}

/** Opens the issue at a place instead of where the member stopped. */
export function issuePageRoute(issueId: string, { page, words, markId }: PlaceInIssue): string {
  const query = new URLSearchParams({
    page: String(page),
    ...(markId && { mark: markId }),
    ...(words && { q: words }),
  })

  return `${issueRoute(issueId)}?${query}`
}

/** The pages that hold the words, on the home of Reading. */
export function pageSearchRoute(query: string): string {
  return `${READING_HOME}?q=${encodeURIComponent(query)}`
}

export function publicationsNamedRoute(query: string): string {
  return `${PUBLICATIONS_ROUTE}?q=${encodeURIComponent(query)}`
}

export function publicationRoute(publicationId: string): string {
  return `${PUBLICATIONS_ROUTE}/${encodeURIComponent(publicationId)}`
}

/** Where a title opens: its list of issues, or the issue itself when it has only one. */
export function openPublicationRoute({ publicId, issueCount, latestIssue }: Publication): string {
  return issueCount === 1 && latestIssue ? issueRoute(latestIssue.publicId) : publicationRoute(publicId)
}
