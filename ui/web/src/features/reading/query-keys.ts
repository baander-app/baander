import { apiPath } from '@/shared/api-client/api-path'
import type { ReadingPublicationIndexSort, ReadingPublicationIssuesSort } from '@/shared/api-client/gen/endpoints'

export interface PublicationListParams {
  page?: number
  limit?: number
  q?: string
  library?: string
  sort?: ReadingPublicationIndexSort
}

export interface IssueSearchParams {
  q: string
  limit: number
}

export interface MarkListParams {
  q?: string
  page?: number
  limit?: number
}

export interface PageParams {
  page: number
  limit: number
}

export interface IssueListParams extends PageParams {
  sort?: ReadingPublicationIssuesSort
  unread?: boolean
}

/** Shaped as the generated client shapes its keys: the path, then the parameters. */
export const readingKeys = {
  publications: (params: PublicationListParams) => ['/api/reading/publications', params] as const,
  publication: (publicationId: string) => [apiPath`/api/reading/publications/${publicationId}`] as const,
  issues: (publicationId: string, params: IssueListParams) =>
    [apiPath`/api/reading/publications/${publicationId}/issues`, params] as const,
  issuesNamed: (params: IssueSearchParams) => ['/api/reading/issues', params] as const,
  pageSearch: (query: string) => ['/api/reading/search', { q: query }] as const,
  issue: (issueId: string) => [apiPath`/api/reading/issues/${issueId}`] as const,
  marks: (issueId: string) => [apiPath`/api/reading/issues/${issueId}/marks`] as const,
  allMarks: (params: MarkListParams) => ['/api/user/reading-marks', params] as const,
  continueReading: (params: PageParams) => ['/api/user/continue-reading', params] as const,
  review: (params: PageParams) => ['/api/admin/reading/review', params] as const,
}
