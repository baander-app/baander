import { useMatches } from 'react-router-dom'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'

/** What a route keeps in its `handle`. */
export interface NamedRoute {
  /** The name of the page, or for the page of one item its kind, until the page knows the name of the item. */
  title: string
}

function isNamed(handle: unknown): handle is NamedRoute {
  return typeof handle === 'object' && handle !== null && 'title' in handle
}

/** Names the open page. It stands before the pages, so that its effect runs before theirs. */
export function RouteTitle() {
  useDocumentTitle(useMatches().map(({ handle }) => handle).findLast(isNamed)?.title)

  return null
}
