import type { MediaSidebarSchema } from './types'
import { yoursSection } from './yours-section'

export const moviesSidebar: MediaSidebarSchema = {
  mediaType: 'movies',
  sections: [
    {
      id: 'movies-quick-jump',
      label: 'Quick Jump',
      type: 'navigation',
      items: [
        { id: 'movies-home', type: 'page_link', label: 'Home', icon: 'home', config: { route: '/movies' } },
        { id: 'movies-browse', type: 'page_link', label: 'Browse', icon: 'compass', config: { route: '/movies/browse' } },
      ],
    },
    {
      id: 'movies-library',
      label: 'Library',
      type: 'navigation',
      items: [
        { id: 'movies-items', type: 'page_link', label: 'All Movies', icon: 'layout-grid', config: { route: '/movies/browse' } },
        { id: 'movies-people', type: 'page_link', label: 'People', icon: 'user-round', config: { route: '/movies/people' } },
        { id: 'movies-directors', type: 'page_link', label: 'Directors', icon: 'clapperboard', config: { route: '/movies/directors' } },
        { id: 'movies-genres', type: 'page_link', label: 'Genres', icon: 'tag', config: { route: '/movies/genres' } },
      ],
    },
    {
      id: 'movies-collections',
      label: 'Collections',
      type: 'navigation',
      items: [
        { id: 'movies-collections-page', type: 'page_link', label: 'Collections', icon: 'library', config: { route: '/movies/collections' } },
        { id: 'movies-favorites', type: 'page_link', label: 'Favorites', icon: 'star', config: { route: '/movies/favorites' } },
      ],
    },
    {
      id: 'movies-discover',
      label: 'Discover',
      type: 'navigation',
      items: [
        { id: 'movies-recently-watched', type: 'page_link', label: 'Recently Watched', icon: 'clock', config: { route: '/movies/recent' } },
      ],
    },
    yoursSection('movies'),
  ],
}
