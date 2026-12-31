import { useMemo } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { usePositionReports } from '@/features/reader/services/use-position-reports'
import { apiPath } from '@/shared/api-client/api-path'
import { applyReadingState, invalidateReadIssues } from '../api/reading-cache'
import type { ReadingState } from '../api/types'

/** Reports the page that the member stands at in an issue. It is null until there is something to report. */
export function useIssuePosition(issueId: string, page: number | null): void {
  const client = useQueryClient()
  const place = useMemo(() => page === null ? null : { page }, [page])

  usePositionReports(apiPath`/api/reading/issues/${issueId}/position`, place, (reading: ReadingState) => {
    applyReadingState(client, issueId, reading)
    invalidateReadIssues(client).catch(() => undefined)
  })
}
