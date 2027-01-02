import { useState } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { isAxiosError } from 'axios'
import { retryOnce } from '@/shared/api-client/query-time-limit'
import { useIssue } from '../api/hooks'
import type { IssueDetail } from '../api/types'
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

/**
 * Whether the open issue has words. The first one that the server recognizes can come while it is open,
 * so an issue without any is watched until then, for this alone. A comic never gets any.
 */
export function useHasText({ publicId, kind, hasText }: IssueDetail): boolean {
  const canHaveWords = kind !== 'comic'
  const [isKnown, setKnown] = useState(canHaveWords && hasText)
  const { data } = useIssue(publicId, canHaveWords && !isKnown)
  if (canHaveWords && !isKnown && data?.data.hasText) setKnown(true)

  return isKnown
}

interface PageAnswer {
  state: { data?: { length: number } }
}

const isEmpty = ({ state }: PageAnswer) => state.data?.length === 0

/**
 * The words of a page stay as they are, but a page without any may be a picture that the server has not
 * read so far, and no update tells when it has. So an empty answer is asked for again when its page is
 * shown again, and not by itself.
 */
const UNTIL_THERE_ARE_WORDS = {
  staleTime: (answer: PageAnswer) => isEmpty(answer) ? 0 : Infinity,
  refetchOnWindowFocus: (answer: PageAnswer) => !isEmpty(answer),
  refetchOnReconnect: (answer: PageAnswer) => !isEmpty(answer),
}

export function usePageText(issueId: string, page: number) {
  return useQuery({
    queryKey: ['reading-page-text', issueId, page],
    queryFn: ({ signal }) => fetchPageText(issueId, page, signal),
    ...UNTIL_THERE_ARE_WORDS,
  })
}

/** What is known of the words of a shown page. */
export interface PageWords {
  /** Null while the words are on their way, and when they could not be read. */
  text: PageText | null
  failed: boolean
  /** Asks for the words again, and for the text of the page if it was empty too. */
  askAgain: () => void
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
    ...UNTIL_THERE_ARE_WORDS,
    placeholderData: page === null ? undefined : () => client
      .getQueriesData<PageWord[]>({ queryKey: ['reading-page-words', issueId, page] })
      .find(([, words]) => words?.length)?.[1]
      ?.map(word => ({ ...word, match: null })),
    select: pageText,
    retry: (count, error) => !isRefused(error) && retryOnce(count, error),
  })

  const askAgain = () => {
    const text = { queryKey: ['reading-page-text', issueId, page], type: 'active', stale: true } as const
    // An answer that is on its way is as good as another one.
    const options = { cancelRefetch: false }
    Promise.all([refetch(options), client.refetchQueries(text, options)]).catch(() => undefined)
  }

  return { text: data ?? null, failed: isError, askAgain }
}

export function useIssueSearch(issueId: string, query: string) {
  return useQuery({
    queryKey: ['reading-issue-search', issueId, query],
    queryFn: ({ signal }) => searchIssue(issueId, query, signal),
    enabled: query !== '',
    staleTime: Infinity,
  })
}

/**
 * Forgets what the server found for words that are searched again, so that it is asked again: pages may
 * have got their words since. A page that had none is asked for its finds again too.
 */
export function useFreshSearch(issueId: string) {
  const client = useQueryClient()

  return (query: string) => {
    Promise.all([
      client.resetQueries({ queryKey: ['reading-issue-search', issueId, query] }),
      client.resetQueries({
        queryKey: ['reading-page-words', issueId],
        predicate: words => words.queryKey[3] === query && isEmpty(words as PageAnswer),
      }),
    ]).catch(() => undefined)
  }
}
