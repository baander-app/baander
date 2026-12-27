import type { MediaSidebarSchema } from './types'
import { yoursSection } from './yours-section'

export const concertsSidebar: MediaSidebarSchema = {
  mediaType: 'concerts',
  sections: [
    {
      id: 'concerts-quick-jump',
      label: 'Quick Jump',
      type: 'navigation',
      items: [
        { id: 'concerts-home', type: 'page_link', label: 'Home', icon: 'home', config: { route: '/concerts' } },
      ],
    },
    yoursSection('concerts'),
  ],
}
