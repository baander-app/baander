import type { Query, QueryClient } from '@tanstack/react-query'

/**
 * Removes a query with everything it read. Its observers move to a new query, which reads again.
 * TanStack moves an observer of a removed query only when its component renders, and a component that
 * showed the pending state before and after the removal has no reason to.
 */
export function dropQuery(client: QueryClient, query: Query): void {
  const observers = [...query.observers]
  query.cancel({ revert: true }).catch(() => undefined)
  query.setState({
    data: undefined,
    dataUpdatedAt: 0,
    error: null,
    errorUpdatedAt: 0,
    status: 'pending',
    fetchStatus: 'idle',
  })
  client.getQueryCache().remove(query)
  for (const observer of observers) observer.setOptions(observer.options)
}
