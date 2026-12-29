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
        { id: 'ebooks-home', type: 'page_link', label: 'Home', icon: 'home', config: { route: '/reading' } },
      ],
    },
    {
      id: 'ebooks-library',
      label: 'Library',
      type: 'navigation',
      items: [
        { id: 'ebooks-publications', type: 'page_link', label: 'All Titles', icon: 'book-open', config: { route: '/reading/publications' } },
      ],
    },
    yoursSection('ebooks'),
  ],
}
