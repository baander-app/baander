import { keepPreviousData, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { toast } from 'sonner'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { CorrectIssueRequest, IssueReviewResource, IssueReviewResourceReason } from '@/shared/api-client/gen/endpoints'
import { retryOnce } from '@/shared/api-client/query-time-limit'
import { saveFile } from '@/shared/utils/save-file'
import { issueFullName, type NamedIssue } from '../lib/issue-label'
import { readingKeys, type IssueSearchParams, type PageParams, type PublicationListParams } from '../query-keys'
import { applyReadingState, invalidateReading, type ItemResponse, type PageResponse } from './reading-cache'
import type { IssueDetail, IssueSummary, PageSearch, Publication, ReadingState } from './types'

export type ReviewReason = IssueReviewResourceReason
export type ReadingReview = IssueReviewResource
/** What a correction changes: a field that is null is emptied, and one that is left out stays. */
export type IssueCorrection = CorrectIssueRequest

export function isGone(error: unknown): boolean {
  return isAxiosError(error) && error.response?.status === 404
}

function retryRead(count: number, error: unknown): boolean {
  return !isGone(error) && retryOnce(count, error)
}

export function usePublications(params: PublicationListParams, enabled = true) {
  return useQuery({
    queryKey: readingKeys.publications(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<Publication>>('/api/reading/publications', { params, signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

export function usePublication(publicationId: string) {
  return useQuery({
    queryKey: readingKeys.publication(publicationId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<Publication>>(
        apiPath`/api/reading/publications/${publicationId}`,
        { signal },
      )
      return response.data
    },
    retry: retryRead,
  })
}

export function usePublicationIssues(publicationId: string, params: PageParams, enabled = true) {
  return useQuery({
    queryKey: readingKeys.issues(publicationId, params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<IssueSummary>>(
        apiPath`/api/reading/publications/${publicationId}/issues`,
        { params, signal },
      )
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

/** The issues whose title and date, week or number hold the words. */
export function useIssuesNamed(params: IssueSearchParams, enabled = true) {
  return useQuery({
    queryKey: readingKeys.issuesNamed(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<IssueSummary>>('/api/reading/issues', { params, signal })
      return response.data
    },
    enabled,
    retry: retryRead,
  })
}

/** The pages of all issues that hold the words. */
export function usePageSearch(query: string) {
  return useQuery({
    queryKey: readingKeys.pageSearch(query),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<PageSearch>>('/api/reading/search', { params: { q: query }, signal })
      return response.data.data
    },
    retry: retryRead,
  })
}

export function useIssue(issueId: string) {
  return useQuery({
    queryKey: readingKeys.issue(issueId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<IssueDetail>>(apiPath`/api/reading/issues/${issueId}`, { signal })
      return response.data
    },
    retry: retryRead,
  })
}

export function useContinueReading(params: PageParams) {
  return useQuery({
    queryKey: readingKeys.continueReading(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<IssueSummary>>('/api/user/continue-reading', { params, signal })
      return response.data
    },
    retry: retryRead,
  })
}

export function useReadingReviews(params: PageParams) {
  return useQuery({
    queryKey: readingKeys.review(params),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<PageResponse<ReadingReview>>('/api/admin/reading/review', { params, signal })
      return response.data
    },
    placeholderData: keepPreviousData,
    retry: retryRead,
  })
}

export function useMarkIssueRead() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: async ({ issueId, read }: { issueId: string; read: boolean }) => {
      const response = await AXIOS_INSTANCE.put<ItemResponse<ReadingState>>(apiPath`/api/reading/issues/${issueId}/read`, { read })
      return response.data
    },
    onSuccess: ({ data }, { issueId }) => {
      applyReadingState(client, issueId, data)
      return invalidateReading(client)
    },
    onError: (_, { read }) => {
      toast.error(`Could not mark the issue as ${read ? 'read' : 'unread'}. Try again.`)
    },
  })
}

/** Saves the original file. The route takes the client's signed request, which a plain link cannot send. */
export function useDownloadIssue() {
  return useMutation({
    mutationFn: async (issue: NamedIssue & { publicId: string }) => {
      const response = await AXIOS_INSTANCE.get<Blob>(
        apiPath`/api/reading/issues/${issue.publicId}/file`,
        { responseType: 'blob' },
      )
      saveFile(response.data, `${issueFullName(issue)}.pdf`)
    },
    onError: () => {
      toast.error('Could not download the issue. Try again.')
    },
  })
}

export function useRenamePublication() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ publicationId, title }: { publicationId: string; title: string }) =>
      AXIOS_INSTANCE.patch(apiPath`/api/admin/reading/publications/${publicationId}`, { title }),
    onSuccess: () => invalidateReading(client),
  })
}

export function useCorrectIssue() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ issueId, correction }: { issueId: string; correction: IssueCorrection }) =>
      AXIOS_INSTANCE.patch(apiPath`/api/admin/reading/issues/${issueId}`, correction),
    onSuccess: () => invalidateReading(client),
  })
}

/** Moves the copies and positions of `joined` into `issueId`, which stays. */
export function useJoinIssues() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ issueId, joined }: { issueId: string; joined: string }) =>
      AXIOS_INSTANCE.post(apiPath`/api/admin/reading/issues/${issueId}/join`, { issue: joined }),
    onSuccess: () => invalidateReading(client),
  })
}

export function useSeparateCopy() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: async ({ issueId, copyId }: { issueId: string; copyId: string }) => {
      const path = apiPath`/api/admin/reading/issues/${issueId}/separate`
      const response = await AXIOS_INSTANCE.post<ItemResponse<IssueDetail>>(path, { copy: copyId })
      return response.data
    },
    onSuccess: () => invalidateReading(client),
  })
}
