import { useEffect, useRef } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import { applyReadingState, invalidateReading } from '../api/reading-cache'
import { PositionReporter } from './position-reporter'

/** Reports where the member stands in an issue. `page` is null until there is something to report. */
export function usePositionReports(issueId: string, page: number | null): void {
  const client = useQueryClient()
  const reporter = useRef<PositionReporter | null>(null)

  useEffect(() => {
    const reports = new PositionReporter(issueId, reading => {
      applyReadingState(client, issueId, reading)
      invalidateReading(client).catch(() => undefined)
    })
    reporter.current = reports

    return () => {
      reports.close()
      reporter.current = null
    }
  }, [client, issueId])

  useEffect(() => {
    if (page !== null) reporter.current?.stand(page)
  }, [issueId, page])
}
