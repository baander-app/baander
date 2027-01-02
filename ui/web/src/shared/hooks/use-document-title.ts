import { useEffect } from 'react'
import { useLocation } from 'react-router-dom'

const PRODUCT = 'Bånder'

/**
 * Names the page in the tab of the browser and in its history, the product last. Without a name, as while it still
 * loads, the title stays as it is.
 *
 * The title of the route is set first, see `RouteTitle`, and the page that shows one item puts the name of the item in
 * its place. Each address sets it again, because two items can have one name.
 */
export function useDocumentTitle(name: string | null | undefined): void {
  const { pathname } = useLocation()

  useEffect(() => {
    if (name) document.title = `${name} · ${PRODUCT}`
  }, [name, pathname])
}
