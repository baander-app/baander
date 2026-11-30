import type { QueryClient } from '@tanstack/react-query'

export function invalidateMovieViews(client: QueryClient) {
  return client.invalidateQueries({
    predicate: ({ queryKey: [path] }) => typeof path === 'string' && (
      path === '/api/movies'
      || path.startsWith('/api/movies/')
      || path.startsWith('/api/user/movies/loved')
      || path === '/api/activity/loved'
      || path === '/api/activity/history'
      || path === '/api/user/movies/recent'
      || path === '/api/user/continue-watching'
    ),
  })
}
