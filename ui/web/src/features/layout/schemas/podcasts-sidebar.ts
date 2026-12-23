import type { MediaSidebarSchema } from './types'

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
  ],
}
