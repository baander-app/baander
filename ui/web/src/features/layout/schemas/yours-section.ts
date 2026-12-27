import { PARTY_ROOMS_ROUTE } from '@/features/party/party-route'
import type { MediaType } from '../stores/media-mode-store'
import type { SidebarSection } from './types'

export const DOWNLOADS_ROUTE = '/downloads'

const YOURS_SUFFIX = '-yours'

/** The last section of every media type. */
export function yoursSection(media: MediaType): SidebarSection {
  return {
    id: `${media}${YOURS_SUFFIX}`,
    label: 'Yours',
    type: 'navigation',
    items: [
      { id: `${media}-parties`, type: 'page_link', label: 'Party rooms', icon: 'users', config: { route: PARTY_ROOMS_ROUTE } },
      { id: `${media}-downloads`, type: 'page_link', label: 'Downloads', icon: 'download', config: { route: DOWNLOADS_ROUTE } },
    ],
  }
}

export function isYoursSection(section: SidebarSection): boolean {
  return section.id.endsWith(YOURS_SUFFIX)
}
