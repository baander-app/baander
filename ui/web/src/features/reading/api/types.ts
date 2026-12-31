import type {
  HighlightRequestColor,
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
  PublicationReadResource,
  PublicationResource,
  ReadingStateResource,
} from '@/shared/api-client/gen/endpoints'
import type { Box } from '../components/reader/word-selection'

export type IssueDesignation = IssueDesignationResource
export type IssueState = IssueSummaryResourceState
export type ReadingState = ReadingStateResource
export type IssueSummary = IssueSummaryResource
export type IssueCopy = IssueCopyResource
export type Publication = PublicationResource
/** The issues of a title that were marked as read together. */
export type ReadTogether = PublicationReadResource
/** Another issue of the same title. */
export type NeighbourIssue = IssueNeighbourResource
export type HighlightColor = HighlightRequestColor
/** The schema gives each box four numbers, which the generated type does not say. */
export type PageMark = Omit<PageMarkResource, 'lines'> & { lines: Box[] | null }
export type MarkInIssue = PageMark & Pick<MarkInIssueResource, 'issue'>
export type Highlight = PageMark & {
  kind: 'highlight'
  text: string
  color: HighlightColor
  lines: Box[]
}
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
