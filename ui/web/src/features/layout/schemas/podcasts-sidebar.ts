import type { MediaSidebarSchema } from './types'
import { yoursSection } from './yours-section'

export const podcastsSidebar: MediaSidebarSchema = {
  mediaType: 'podcasts',
  sections: [
    {
      id: 'podcasts-quick-jump',
      label: 'Quick Jump',
      type: 'navigation',
      items: [
        { id: 'podcasts-home', type: 'page_link', label: 'Home', icon: 'home', config: { route: '/podcasts' } },
      ],
    },
    {
      id: 'podcasts-library',
      label: 'Library',
      type: 'navigation',
      items: [
        { id: 'podcasts-shows', type: 'page_link', label: 'All Shows', icon: 'layout-grid', config: { route: '/podcasts/shows' } },
      ],
    },
    yoursSection('podcasts'),
  ],
}
