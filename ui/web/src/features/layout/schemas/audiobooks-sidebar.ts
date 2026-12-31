import type { MediaSidebarSchema } from './types'
import { yoursSection } from './yours-section'

export const audiobooksSidebar: MediaSidebarSchema = {
  mediaType: 'audiobooks',
  sections: [
    {
      id: 'audiobooks-quick-jump',
      label: 'Quick Jump',
      type: 'navigation',
      items: [
        { id: 'audiobooks-home', type: 'page_link', label: 'Home', icon: 'home', config: { route: '/audiobooks' } },
      ],
    },
    {
      id: 'audiobooks-library',
      label: 'Library',
      type: 'navigation',
      items: [
        { id: 'audiobooks-books', type: 'page_link', label: 'All Audiobooks', icon: 'layout-grid', config: { route: '/audiobooks/books' } },
        { id: 'audiobooks-authors', type: 'page_link', label: 'Authors', icon: 'user-round', config: { route: '/audiobooks/authors' } },
        { id: 'audiobooks-series', type: 'page_link', label: 'Series', icon: 'layers', config: { route: '/audiobooks/series' } },
      ],
    },
    yoursSection('audiobooks'),
  ],
}
