import { MemberMoviesPage } from '../components/MemberMoviesPage'

export function MoviesRecentlyWatchedPage() {
  return <MemberMoviesPage title="Recently Watched" path="/api/user/movies/recent" emptyText="Movies you watch will appear here." />
}
