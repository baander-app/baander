import { MemberMoviesPage } from '../components/MemberMoviesPage'

export function MovieFavoritesPage() {
  return <MemberMoviesPage title="Favorites" path="/api/user/movies/loved" emptyText="Favorite a movie from its menu to find it here." />
}
