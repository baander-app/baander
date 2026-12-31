import { useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { retryOnce } from '@/shared/api-client/query-time-limit'
import { pageText, type PageText, type PageWord } from '../components/reader/word-selection'
import { fetchIssue, fetchPageText, fetchPageWords, searchIssue } from './reader-api'

/**
 * The issue as it stands when the reader opens. Nothing cached answers it, because another device may
 * have reported a later page, and nothing refreshes it, because a report must not turn an open page.
 */
export function useOpenedIssue(issueId: string) {
  return useQuery({
    queryKey: ['reading-issue-opened', issueId],
    queryFn: ({ signal }) => fetchIssue(issueId, signal),
    staleTime: Infinity,
    gcTime: 0,
  })
}

export function usePageText(issueId: string, page: number) {
  return useQuery({
    queryKey: ['reading-page-text', issueId, page],
    queryFn: ({ signal }) => fetchPageText(issueId, page, signal),
    staleTime: Infinity,
  })
}

/** What is known of the words of a shown page. */
export interface PageWords {
  /** Null while the words are on their way, and when they could not be read. */
  text: PageText | null
  failed: boolean
  retry: () => void
}

function isRefused(error: unknown): boolean {
  const status = isAxiosError(error) ? error.response?.status : undefined

  return status !== undefined && status < 500
}

/**
 * The words of a page. They are the same for every query, so while another one is asked for, those that
 * are known stay without its finds.
 *
 * @param page null while there is nothing to ask for
 */
export function usePageWords(issueId: string, page: number | null, query: string): PageWords {
  const client = useQueryClient()
  const { data, isError, refetch } = useQuery({
    queryKey: ['reading-page-words', issueId, page, query],
    queryFn: ({ signal }) => fetchPageWords(issueId, page!, query, signal),
    enabled: page !== null,
    staleTime: Infinity,
    placeholderData: () => client
      .getQueriesData<PageWord[]>({ queryKey: ['reading-page-words', issueId, page] })
      .find(([, words]) => words !== undefined)?.[1]
      ?.map(word => ({ ...word, match: null })),
    select: pageText,
    retry: (count, error) => !isRefused(error) && retryOnce(count, error),
  })

  return { text: data ?? null, failed: isError, retry: () => { refetch().catch(() => undefined) } }
}

export function useIssueSearch(issueId: string, query: string) {
  return useQuery({
    queryKey: ['reading-issue-search', issueId, query],
    queryFn: ({ signal }) => searchIssue(issueId, query, signal),
    enabled: query !== '',
    staleTime: Infinity,
  })
}
