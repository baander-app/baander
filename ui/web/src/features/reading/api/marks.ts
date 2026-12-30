import { useMemo } from 'react'
import { keepPreviousData, useMutation, useMutationState, useQuery, useQueryClient } from '@tanstack/react-query'
import { retryRead, type ItemResponse, type PageResponse } from '@/shared/api-client/answers'
import {
  getReadingMarks,
  readingIssueBookmarkRemove,
  readingIssueBookmarkSet,
  readingIssueMarks,
} from '@/shared/api-client/gen/endpoints'
import { withBookmark, withBookmarkChanges, type BookmarkChange } from '../lib/page-marks'
import { readingKeys, type MarkListParams } from '../query-keys'
import type { MarkInIssue, PageMark } from './types'

const NO_MARKS: PageMark[] = []

const BOOKMARK_CHANGES = 'reading-bookmark-changes'

const bookmarkChanges = (issueId: string) => [BOOKMARK_CHANGES, issueId] as const

/**
 * The member's marks in an issue, with the changes that the server has not answered yet. A refused
 * change is gone from them again, whatever was read in the meantime.
 */
export function useIssueMarks(issueId: string) {
  const { data, isPending, isLoadingError, refetch } = useQuery({
    queryKey: readingKeys.marks(issueId),
    queryFn: ({ signal }) => readingIssueMarks(issueId, { signal }),
    retry: retryRead,
  })
  const changes = useMutationState({
    filters: { mutationKey: bookmarkChanges(issueId), status: 'pending' },
    select: ({ state }) => state.variables as BookmarkChange,
  })
  const stored = data?.data ?? NO_MARKS
  const marks = useMemo(() => withBookmarkChanges(stored, changes), [stored, changes])

  return { marks, isPending, isLoadingError, refetch }
}

/** Sets or removes bookmarks of an issue, one after the other, so that the last press on a page counts. */
export function useChangeBookmark(issueId: string) {
  const client = useQueryClient()
  return useMutation({
    mutationKey: bookmarkChanges(issueId),
    scope: { id: bookmarkChanges(issueId).join() },
    mutationFn: async (change: BookmarkChange) => {
      const { page } = change
      if (change.action === 'remove') {
        await readingIssueBookmarkRemove(issueId, page)
        return null
      }
      const { data } = await readingIssueBookmarkSet(issueId, page, change.note === undefined ? {} : { note: change.note })
      return data
    },
    onSuccess: (mark, { page }) => {
      client.setQueryData<ItemResponse<PageMark[]>>(readingKeys.marks(issueId), answer => (
        answer && { data: withBookmark(answer.data, page, mark) }
      ))
      client.setQueriesData<PageResponse<MarkInIssue>>({ queryKey: ['/api/user/reading-marks'] }, answer => answer && {
        ...answer,
        data: answer.data.flatMap(listed => {
          if (listed.issue.publicId !== issueId || listed.page !== page) return listed

          return mark ? { ...listed, ...mark } : []
        }),
      })
      client.invalidateQueries({ queryKey: readingKeys.marks(issueId) }).catch(() => undefined)
      client.invalidateQueries({ queryKey: ['/api/user/reading-marks'] }).catch(() => undefined)
    },
  })
}

/** The member's marks in all issues, the last changed first, without those that are being removed. */
export function useReadingMarks(params: MarkListParams) {
  const removed = useMutationState({
    filters: { mutationKey: [BOOKMARK_CHANGES], status: 'pending' },
    select: ({ state, options }) => {
      const { action, page } = state.variables as BookmarkChange

      return action === 'remove' ? `${options.mutationKey?.[1]}:${page}` : null
    },
  })
  const { data, isPending, isLoadingError, refetch } = useQuery({
    queryKey: readingKeys.allMarks(params),
    queryFn: ({ signal }): Promise<PageResponse<MarkInIssue>> => getReadingMarks(params, { signal }),
    placeholderData: keepPreviousData,
    retry: retryRead,
  })
  const marks = useMemo(
    () => data?.data.filter(({ issue, page }) => !removed.includes(`${issue.publicId}:${page}`)) ?? [],
    [data, removed],
  )

  return { marks, meta: data?.meta, isPending, isLoadingError, refetch }
}
