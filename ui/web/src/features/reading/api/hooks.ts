import { keepPreviousData, useIsMutating, useMutation, useQuery, useQueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import { retryRead, type ItemResponse, type PageResponse } from '@/shared/api-client/answers'
import { apiPath } from '@/shared/api-client/api-path'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type {
  CorrectIssueRequest,
  IssueReviewResource,
  IssueReviewResourceReason,
  RenamePublicationRequest,
} from '@/shared/api-client/gen/endpoints'
import { saveFile } from '@/shared/utils/save-file'
import { issueFileName } from '../lib/issue-label'
import { issueCountText } from '../lib/issue-state'
import {
  readingKeys,
  type IssueListParams,
  type IssueSearchParams,
  type PageParams,
  type PublicationListParams,
} from '../query-keys'
import { applyReadingState, invalidateReading } from './reading-cache'
import type { IssueDetail, IssueSummary, PageSearch, Publication, ReadingState, ReadTogether } from './types'

export type ReviewReason = IssueReviewResourceReason
export type ReadingReview = IssueReviewResource
/** What a correction changes: a field that is null is emptied, and one that is left out stays. */
export type IssueCorrection = CorrectIssueRequest
/** What a correction of a title changes; what is left out stays. */
export type TitleCorrection = RenamePublicationRequest

/** Longer than the default, to leave the time to reach the button. */
const NOTICE_MS = 8000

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

export function usePublicationIssues(publicationId: string, params: IssueListParams, enabled = true) {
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

/** The issues whose title and date, week, number or story hold the words. */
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

/**
 * Forgets what was found for words that are searched again, so that the server is asked again: pages that
 * it has read since arrive with no live update.
 */
export function useFreshPageSearch() {
  const client = useQueryClient()

  return (query: string) => {
    client.resetQueries({ queryKey: readingKeys.pageSearch(query) }).catch(() => undefined)
  }
}

export function useIssue(issueId: string, enabled = true) {
  return useQuery({
    queryKey: readingKeys.issue(issueId),
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<ItemResponse<IssueDetail>>(apiPath`/api/reading/issues/${issueId}`, { signal })
      return response.data
    },
    enabled,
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

/** Marks every unread issue of a title as read. Nothing but its answer leads back, so the notice holds that. */
export function useReadAllIssues(publicationId: string) {
  const client = useQueryClient()
  const undo = useMutation({
    mutationFn: async (read: ReadTogether) => {
      const path = apiPath`/api/reading/publications/${publicationId}/read/undo`
      const response = await AXIOS_INSTANCE.post<ItemResponse<{ issues: number }>>(path, read)
      return response.data.data
    },
    onSuccess: ({ issues }) => {
      toast(issues === 0
        ? 'Nothing was left to undo.'
        : `${issueCountText(issues)} ${issues === 1 ? 'is' : 'are'} unread again`)
    },
    onError: (_, read) => {
      toast.error('Could not mark the issues as unread again.', {
        duration: NOTICE_MS,
        action: { label: 'Try again', onClick: () => { undo.mutate(read) } },
      })
    },
    onSettled: () => invalidateReading(client),
  })

  return useMutation({
    mutationFn: async () => {
      const path = apiPath`/api/reading/publications/${publicationId}/read`
      const response = await AXIOS_INSTANCE.put<ItemResponse<ReadTogether>>(path)
      return response.data.data
    },
    onSuccess: read => {
      const { issues } = read
      if (issues === 0) {
        toast('All issues are read already.')
        return
      }
      toast(`${issueCountText(issues)} ${issues === 1 ? 'was' : 'were'} marked as read`, {
        duration: NOTICE_MS,
        action: { label: 'Undo', onClick: () => { undo.mutate(read) } },
      })
    },
    onError: () => {
      toast.error('Could not mark the issues as read. Try again.')
    },
    // Also after a failure: the answer may have been lost on its way, and not the request.
    onSettled: () => invalidateReading(client),
  })
}

/** Whether the member loves a title, which the title says itself, and the way to change it. */
export function usePublicationLove({ publicId, loved }: Pick<Publication, 'publicId' | 'loved'>) {
  const client = useQueryClient()
  const mutationKey = ['love', 'publication', publicId]
  const isWriting = useIsMutating({ mutationKey }) > 0
  const write = useMutation({
    mutationKey,
    mutationFn: (love: boolean) => {
      const path = apiPath`/api/user/publications/loved/${publicId}`
      return love ? AXIOS_INSTANCE.put(path) : AXIOS_INSTANCE.delete(path)
    },
    onError: () => {
      toast.error('Could not update Favorites. Try again.')
    },
    onSettled: () => invalidateReading(client),
  })

  return {
    loved,
    label: loved ? 'Remove from Favorites' : 'Add to Favorites',
    disabled: isWriting,
    toggle: () => write.mutate(!loved),
  }
}

/** Saves the original file. The route takes the client's signed request, which a plain link cannot send. */
export function useDownloadIssue() {
  return useMutation({
    mutationFn: async (issue: IssueDetail) => {
      const response = await AXIOS_INSTANCE.get<Blob>(
        apiPath`/api/reading/issues/${issue.publicId}/file`,
        { responseType: 'blob' },
      )
      saveFile(response.data, issueFileName(issue))
    },
    onError: () => {
      toast.error('Could not download the issue. Try again.')
    },
  })
}

export function useCorrectPublication() {
  const client = useQueryClient()
  return useMutation({
    mutationFn: ({ publicationId, correction }: { publicationId: string; correction: TitleCorrection }) =>
      AXIOS_INSTANCE.patch(apiPath`/api/admin/reading/publications/${publicationId}`, correction),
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
