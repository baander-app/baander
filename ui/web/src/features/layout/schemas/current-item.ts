import { resolvePath, type Path } from 'react-router-dom'
import type { SidebarItemData } from '../stores/sidebar-store'
import type { SidebarSection } from './types'

/** An issue belongs to the titles, although its address does not lie below theirs. */
const ISSUES = /^\/reading\/issues\//

/**
 * The item that stands for the page at `location`: the one with the longest path at or above it, then
 * with the most of its query. Of items that lead to the same page it is the last, because the quick
 * links come before the library that they shorten the way to.
 */
export function currentItem(
  sections: readonly SidebarSection[],
  location: Pick<Path, 'pathname' | 'search'>,
): SidebarItemData | null {
  const place = location.pathname.replace(ISSUES, '/reading/publications/')
  const query = new URLSearchParams(location.search)
  let current: SidebarItemData | null = null
  let longest = 0
  let most = 0

  for (const item of sections.flatMap((section) => section.items)) {
    const route = item.config?.route
    if (typeof route !== 'string' || route === '') continue

    const { pathname, search } = resolvePath(route, '/')
    if (place !== pathname && !place.startsWith(`${pathname}/`)) continue

    const asked = [...new URLSearchParams(search)]
    if (!asked.every(([name, value]) => query.getAll(name).includes(value))) continue
    if (pathname.length < longest || (pathname.length === longest && asked.length < most)) continue

    current = item
    longest = pathname.length
    most = asked.length
  }

  return current
}
