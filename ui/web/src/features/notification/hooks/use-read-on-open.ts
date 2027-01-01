import { useEffect } from 'react'
import type { UseQueryResult } from '@tanstack/react-query'

/**
 * Reads a query again each time the component that shows it opens, over what is cached. Live updates tell of a member's
 * own changes, but not of what an administrator turns on or off for the whole server.
 */
export function useReadOnOpen({ refetch }: Pick<UseQueryResult, 'refetch'>, isNeeded = true): void {
  useEffect(() => {
    // The first read, which the query has started itself, is enough.
    if (isNeeded) refetch({ cancelRefetch: false })
  }, [refetch, isNeeded])
}
