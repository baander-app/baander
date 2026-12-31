import { useMemo } from 'react'
import { isAxiosError } from 'axios'
import {
  keepPreviousData,
  useMutation,
  useMutationState,
  useQuery,
  useQueryClient,
  type QueryClient,
} from '@tanstack/react-query'
import { retryRead, type ItemResponse, type PageResponse } from '@/shared/api-client/answers'
import {
  getReadingMarks,
  readingIssueBookmarkRemove,
  readingIssueBookmarkSet,
  readingIssueHighlightAdd,
  readingIssueMarks,
  readingMarkChange,
  readingMarkRemove,
} from '@/shared/api-client/gen/endpoints'
import { removes, withMarkChange, withMarkChanges, type MarkChange } from '../lib/page-marks'
import { readingKeys, type MarkListParams } from '../query-keys'
import type { MarkInIssue, PageMark } from './types'

const NO_MARKS: PageMark[] = []

const MARK_CHANGES = 'reading-mark-changes'

const markChanges = (issueId: string) => [MARK_CHANGES, issueId] as const

/**
 * A highlight that was changed before the server had answered for it is known by its key alone. The
 * changes run one after the other, so its id is there when this one is sent.
 */
function withStoredId(client: QueryClient, issueId: string, change: MarkChange): MarkChange {
  if (change.action !== 'change' && change.action !== 'remove') return change
  const added = client.getMutationCache().find<PageMark | null, Error, MarkChange>({
    mutationKey: markChanges(issueId),
    predicate: ({ state: { variables } }) => (
      (variables as MarkChange | undefined)?.action === 'highlight'
      && (variables as MarkChange & { action: 'highlight' }).key === change.markId
    ),
  })

  return { ...change, markId: added?.state.data?.publicId ?? change.markId }
}

async function fetchIssueMarks(issueId: string, signal?: AbortSignal): Promise<ItemResponse<PageMark[]>> {
  return await readingIssueMarks(issueId, { signal }) as ItemResponse<PageMark[]>
}

/**
 * The member's marks in an issue, with the changes that the server has not answered yet. A refused
 * change is gone from them again, whatever was read in the meantime.
 */
export function useIssueMarks(issueId: string) {
  const client = useQueryClient()
  const { data, isPending, isLoadingError, refetch } = useQuery({
    queryKey: readingKeys.marks(issueId),
    queryFn: ({ signal }) => fetchIssueMarks(issueId, signal),
    retry: retryRead,
  })
  const changes = useMutationState({
    filters: { mutationKey: markChanges(issueId), status: 'pending' },
    select: ({ state }) => withStoredId(client, issueId, state.variables as MarkChange),
  })
  const stored = data?.data ?? NO_MARKS
  const marks = useMemo(() => withMarkChanges(stored, changes), [stored, changes])

  return { marks, isPending, isLoadingError, refetch }
}

/**
 * Adds a highlight once. Every request adds one, so when it is unclear whether the server took the first
 * one, its marks are read instead of asking again.
 */
async function addHighlight(issueId: string, { passage, color, note }: MarkChange & { action: 'highlight' }): Promise<PageMark> {
  try {
    const { data } = await readingIssueHighlightAdd(issueId, { ...passage, color, note })

    return data as PageMark
  } catch (error) {
    const status = isAxiosError(error) ? error.response?.status : undefined
    if (!isAxiosError(error) || (status !== undefined && status < 500)) throw error
    const { data } = await fetchIssueMarks(issueId).catch(() => ({ data: NO_MARKS }))
    const added = data.find(mark => (
      mark.page === passage.page
      && mark.text === passage.text
      && mark.color === color
      && JSON.stringify(mark.lines) === JSON.stringify(passage.lines)
    ))
    if (!added) throw error

    return added
  }
}

async function sendMarkChange(issueId: string, change: MarkChange): Promise<PageMark | null> {
  switch (change.action) {
    case 'bookmark': {
      const { page, note } = change

      return (await readingIssueBookmarkSet(issueId, page, note === undefined ? {} : { note })).data as PageMark
    }
    case 'unbookmark':
      await readingIssueBookmarkRemove(issueId, change.page)
      return null
    case 'highlight':
      return addHighlight(issueId, change)
    case 'change': {
      const { markId, note, color } = change

      return (await readingMarkChange(markId, { note, color })).data as PageMark
    }
    case 'remove':
      await readingMarkRemove(change.markId)
      return null
  }
}

/** Changes the marks of an issue, one after the other, so that the last press counts. */
export function useChangeMarks(issueId: string) {
  const client = useQueryClient()
  return useMutation({
    mutationKey: markChanges(issueId),
    scope: { id: markChanges(issueId).join() },
    mutationFn: (change: MarkChange) => sendMarkChange(issueId, withStoredId(client, issueId, change)),
    onSuccess: (answer, sent) => {
      const change = withStoredId(client, issueId, sent)
      client.setQueryData<ItemResponse<PageMark[]>>(readingKeys.marks(issueId), stored => (
        stored && { data: withMarkChange(stored.data, change, answer) }
      ))
      client.setQueriesData<PageResponse<MarkInIssue>>({ queryKey: ['/api/user/reading-marks'] }, listed => listed && {
        ...listed,
        data: listed.data.flatMap(mark => {
          if (mark.issue.publicId !== issueId) return mark
          if (removes(change, mark)) return []

          return mark.publicId === answer?.publicId ? { ...mark, ...answer } : mark
        }),
      })
      client.invalidateQueries({ queryKey: readingKeys.marks(issueId) }).catch(() => undefined)
      client.invalidateQueries({ queryKey: ['/api/user/reading-marks'] }).catch(() => undefined)
    },
  })
}

/** The member's marks in all issues, the last changed first, without those that are being removed. */
export function useReadingMarks(params: MarkListParams) {
  const changes = useMutationState({
    filters: { mutationKey: [MARK_CHANGES], status: 'pending' },
    select: ({ state, options }) => ({ issueId: options.mutationKey?.[1], change: state.variables as MarkChange }),
  })
  const { data, isPending, isLoadingError, refetch } = useQuery({
    queryKey: readingKeys.allMarks(params),
    queryFn: async ({ signal }) => await getReadingMarks(params, { signal }) as PageResponse<MarkInIssue>,
    placeholderData: keepPreviousData,
    retry: retryRead,
  })
  const marks = useMemo(() => {
    const isBeingRemoved = (mark: MarkInIssue) => (
      changes.some(({ issueId, change }) => issueId === mark.issue.publicId && removes(change, mark))
    )

    return data?.data.filter(mark => !isBeingRemoved(mark)) ?? []
  }, [data, changes])

  return { marks, meta: data?.meta, isPending, isLoadingError, refetch }
}
