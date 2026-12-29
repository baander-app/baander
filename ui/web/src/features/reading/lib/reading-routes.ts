import type { Publication } from '../api/types'

export const READING_HOME = '/reading'
export const PUBLICATIONS_ROUTE = '/reading/publications'

export function issueRoute(issueId: string): string {
  return `/reading/issues/${encodeURIComponent(issueId)}`
}

export function publicationRoute(publicationId: string): string {
  return `${PUBLICATIONS_ROUTE}/${encodeURIComponent(publicationId)}`
}

/** Where a title opens: its list of issues, or the issue itself when it has only one. */
export function openPublicationRoute({ publicId, issueCount, latestIssue }: Publication): string {
  return issueCount === 1 && latestIssue ? issueRoute(latestIssue.publicId) : publicationRoute(publicId)
}
