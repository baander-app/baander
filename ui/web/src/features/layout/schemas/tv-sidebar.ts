import type { MediaSidebarSchema } from './types'
import { yoursSection } from './yours-section'

export const tvSidebar: MediaSidebarSchema = {
  mediaType: 'tv',
  sections: [
    {
      id: 'tv-quick-jump',
      label: 'Quick Jump',
      type: 'navigation',
      items: [
        { id: 'tv-home', type: 'page_link', label: 'Home', icon: 'home', config: { route: '/tv' } },
        { id: 'tv-browse', type: 'page_link', label: 'Browse', icon: 'compass', config: { route: '/tv/browse' } },
      ],
    },
    {
      id: 'tv-library',
      label: 'Library',
      type: 'navigation',
      items: [
        { id: 'tv-shows', type: 'page_link', label: 'Shows', icon: 'layout-grid', config: { route: '/tv/shows' } },
      ],
    },
    yoursSection('tv'),
  ],
}
