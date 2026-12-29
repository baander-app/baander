import { useQuery } from '@tanstack/react-query'
import { fetchIssue, fetchPageText, searchIssue } from './reader-api'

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

export function useIssueSearch(issueId: string, query: string) {
  return useQuery({
    queryKey: ['reading-issue-search', issueId, query],
    queryFn: ({ signal }) => searchIssue(issueId, query, signal),
    enabled: query !== '',
    staleTime: Infinity,
  })
}
