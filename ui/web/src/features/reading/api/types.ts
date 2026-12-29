import type {
  IssueCopyResource,
  IssueDesignationResource,
  IssueDetailResource,
  IssueSummaryResource,
  IssueSummaryResourceState,
  PublicationResource,
  ReadingStateResource,
} from '@/shared/api-client/gen/endpoints'

export type IssueDesignation = IssueDesignationResource
export type IssueState = IssueSummaryResourceState
export type ReadingState = ReadingStateResource
export type IssueSummary = IssueSummaryResource
export type IssueCopy = IssueCopyResource
export type Publication = PublicationResource
/** The schema gives each page size two numbers, which the generated type does not say. */
export type IssueDetail = Omit<IssueDetailResource, 'pageSizes'> & { pageSizes: [number, number][] }
