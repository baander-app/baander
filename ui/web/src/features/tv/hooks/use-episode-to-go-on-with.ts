import { useGetContinueWatching, useGetUpNext, type ViewingRowResource } from '@/shared/api-client/gen/endpoints'

const ROWS = 100
const ONCE = { query: { retry: false } }

/**
 * The episode of a series that somebody has begun, or else the one that is up next. It is `undefined` until the server
 * has answered, and `null` when there is none or the server could not say. The rows name their series, but not by an id.
 */
export function useEpisodeToGoOnWith(seriesName: string): ViewingRowResource | null | undefined {
  const begun = useGetContinueWatching({ kind: 'episode', limit: ROWS }, ONCE)
  const upNext = useGetUpNext({ limit: ROWS }, ONCE)
  if (begun.isPending || upNext.isPending) return undefined

  return [...(begun.data?.data.items ?? []), ...(upNext.data?.data.items ?? [])]
    .find(row => row.titleKind === 'episode' && row.seriesTitle === seriesName) ?? null
}
