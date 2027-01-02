import type { QueryClient, QueryKey } from '@tanstack/react-query'

/**
 * Reads what a change has made old. TanStack Query reuses a first read that is still on its way, although the server may
 * have answered that before the change, so such a one is given up.
 */
export async function readAgain(client: QueryClient, queryKey: QueryKey): Promise<void> {
  await client.cancelQueries({ queryKey, predicate: ({ state }) => state.data === undefined })
  await client.invalidateQueries({ queryKey })
}
