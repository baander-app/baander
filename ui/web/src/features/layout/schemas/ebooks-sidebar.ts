import type { MediaSidebarSchema } from './types'
import { yoursSection } from './yours-section'

export const ebooksSidebar: MediaSidebarSchema = {
  mediaType: 'ebooks',
  sections: [
    {
      id: 'ebooks-quick-jump',
      label: 'Quick Jump',
      type: 'navigation',
      items: [
        { id: 'ebooks-home', type: 'page_link', label: 'Home', icon: 'home', config: { route: '/ebooks' } },
      ],
    },
    yoursSection('ebooks'),
  ],
}
