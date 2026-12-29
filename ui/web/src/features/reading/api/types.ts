export type IssueDesignation = {
  date: string | null
  week: number | null
  number: number | null
  year: number | null
}

export type IssueState = 'readable' | 'damaged' | 'encrypted' | 'unsupported' | 'unavailable'

export type ReadingState = {
  page: number | null
  readAt: string | null
  updatedAt: string | null
}

export type IssueSummary = {
  publicId: string
  publication: { publicId: string; title: string }
  designation: IssueDesignation
  pageCount: number | null
  coverUrl: string | null
  state: IssueState
  reading: ReadingState
  libraryPublicId: string
}

export type IssueCopy = {
  publicId: string
  path: string
  size: number
  available: boolean
  hasText: boolean
  pageCount: number | null
}

export type IssueDetail = IssueSummary & {
  pageSizes: [number, number][]
  hasText: boolean
  canDownload: boolean
  copies?: IssueCopy[]
}

export type Publication = {
  publicId: string
  title: string
  libraryPublicId: string
  issueCount: number
  unreadCount: number
  latestIssue: IssueSummary | null
}
