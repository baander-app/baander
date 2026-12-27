import { PARTY_INVITATIONS_ROUTE, PARTY_ROOMS_ROUTE } from '@/features/party/party-route'
import type { SidebarItemData } from '../stores/sidebar-store'
import type { SidebarSection } from './types'
import { DOWNLOADS_ROUTE, isYoursSection } from './yours-section'

export interface SidebarAudience {
  /** A guest cannot own a party room. */
  guest: boolean
  /** Whether this app keeps downloads. */
  downloads: boolean
}

/** What this app shows an account of an item, or null for nothing. */
function shownItem(item: SidebarItemData, { guest, downloads }: SidebarAudience): SidebarItemData | null {
  if (item.type === 'panel_action') return item

  const route = item.config?.route
  if (!route) return null
  if (route === DOWNLOADS_ROUTE && !downloads) return null
  if (route === PARTY_ROOMS_ROUTE && guest) {
    return { ...item, label: 'Party invitations', config: { ...item.config, route: PARTY_INVITATIONS_ROUTE } }
  }

  return item
}

/**
 * What the navigation shows of the stored `sections`, which an editor changes and which stay as they
 * are: a section of `tvLibraries` stands before the "Yours" section, and a section without anything
 * to show is left out.
 */
export function shownSections(
  sections: readonly SidebarSection[],
  audience: SidebarAudience,
  tvLibraries: SidebarItemData[] = [],
): SidebarSection[] {
  const shown = sections
    .filter((section) => section.type === 'navigation')
    .map((section): SidebarSection => ({
      ...section,
      items: section.items.flatMap((item) => shownItem(item, audience) ?? []),
    }))
  const yours = shown.findIndex(isYoursSection)
  shown.splice(yours === -1 ? shown.length : yours, 0, {
    id: 'tv-member-libraries',
    label: 'TV libraries',
    type: 'navigation',
    items: tvLibraries,
  })

  return shown.filter((section) => section.items.length > 0)
}
