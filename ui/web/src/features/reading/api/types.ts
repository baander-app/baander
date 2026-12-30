import type {
  IssueCopyResource,
  IssueDesignationResource,
  IssueDetailResource,
  IssueNeighbourResource,
  IssueSummaryResource,
  IssueSummaryResourceState,
  MarkInIssueResource,
  MatchingIssueResource,
  MatchingPageResource,
  PageMarkResource,
  PublicationResource,
  ReadingStateResource,
} from '@/shared/api-client/gen/endpoints'

export type IssueDesignation = IssueDesignationResource
export type IssueState = IssueSummaryResourceState
export type ReadingState = ReadingStateResource
export type IssueSummary = IssueSummaryResource
export type IssueCopy = IssueCopyResource
export type Publication = PublicationResource
/** Another issue of the same title. */
export type NeighbourIssue = IssueNeighbourResource
export type PageMark = PageMarkResource
export type MarkInIssue = MarkInIssueResource
export type MatchingIssue = MatchingIssueResource
export type MatchingPage = MatchingPageResource
/** The schema gives each page size two numbers, which the generated type does not say. */
export type IssueDetail = Omit<IssueDetailResource, 'pageSizes'> & { pageSizes: [number, number][] }

/** At most 50 pages in all; `total` counts every page that holds the words. */
export interface PageSearch {
  total: number
  issues: MatchingIssue[]
}

export interface IssueSearch {
  total: number
  pages: MatchingPage[]
}
