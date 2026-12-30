import type { QueryClient } from '@tanstack/react-query'

/**
 * A correction can give an item other files and chapters. What plays goes on with those it knows, so
 * nothing is read now: the player reads the item when it opens it the next time.
 */
export function expireSpokenItems(client: QueryClient): Promise<void> {
  return client.invalidateQueries({
    predicate: ({ queryKey: [path] }) => typeof path === 'string' && path.startsWith('/api/spoken-items/'),
    refetchType: 'none',
  })
}
