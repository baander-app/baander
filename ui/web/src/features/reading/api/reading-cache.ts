import type { QueryClient } from '@tanstack/react-query'
import type { ItemResponse, PageResponse } from '@/shared/api-client/answers'
import { isBeingRead } from '../lib/issue-state'
import { readingKeys } from '../query-keys'
import type { IssueDetail, IssueSummary, Publication, ReadingState } from './types'

const issueLists = /^\/api\/reading\/(?:publications\/[^/]+\/)?issues$/

function pathOf(queryKey: readonly unknown[]): string {
  return typeof queryKey[0] === 'string' ? queryKey[0] : ''
}

/** Shows a member's new position or read mark wherever the issue is cached, before any list is read again. */
export function applyReadingState(client: QueryClient, issueId: string, reading: ReadingState): void {
  const withState = <T extends IssueSummary>(issue: T): T => (
    issue.publicId === issueId ? { ...issue, reading } : issue
  )

  client.setQueriesData<ItemResponse<IssueDetail>>(
    { queryKey: readingKeys.issue(issueId), exact: true },
    answer => answer && { ...answer, data: withState(answer.data) },
  )
  client.setQueriesData<PageResponse<IssueSummary>>(
    { predicate: ({ queryKey }) => issueLists.test(pathOf(queryKey)) },
    answer => answer && { ...answer, data: answer.data.map(withState) },
  )
  client.setQueriesData<PageResponse<IssueSummary>>(
    { predicate: ({ queryKey }) => pathOf(queryKey) === '/api/user/continue-reading' },
    answer => answer && { ...answer, data: answer.data.map(withState).filter(issue => isBeingRead(issue.reading)) },
  )
  client.setQueriesData<PageResponse<Publication>>(
    { predicate: ({ queryKey }) => pathOf(queryKey) === '/api/reading/publications' },
    answer => answer && {
      ...answer,
      data: answer.data.map(publication => ({
        ...publication,
        latestIssue: publication.latestIssue && withState(publication.latestIssue),
      })),
    },
  )
}

/** After a turn: what shows how far a member is, which the marks do not. */
export function invalidateReadIssues(client: QueryClient): Promise<void> {
  return client.invalidateQueries({
    predicate: ({ queryKey }) => {
      const path = pathOf(queryKey)

      return (path.startsWith('/api/reading/') && !path.endsWith('/marks')) || path === '/api/user/continue-reading'
    },
  })
}

export function invalidateReading(client: QueryClient): Promise<void> {
  return client.invalidateQueries({
    predicate: ({ queryKey }) => {
      const path = pathOf(queryKey)
      return path.startsWith('/api/reading/')
        || path === '/api/user/continue-reading'
        || path === '/api/user/reading-marks'
        || path === '/api/admin/reading/review'
    },
  })
}
