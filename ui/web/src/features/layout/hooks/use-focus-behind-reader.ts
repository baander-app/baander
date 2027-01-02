import { useEffect, useRef } from 'react'
import { useLocation } from 'react-router-dom'
import { isReaderPath } from '@/features/reader/lib/reader-paths'
import { pageHeading } from '@/shared/hooks/use-corrections'

/** The card of a list that has to be read from the server first is waited for this long. */
const PATIENCE_MS = 5000

/** What of a control survives that its page is built anew. */
interface Opener {
  tag: string
  href: string | null
  name: string
}

function openerOf(target: EventTarget | null): Opener | null {
  const control = target instanceof Element ? target.closest('a[href], button') : null
  // What lies over the page, such as a menu, is gone with it. The control below had the focus before.
  if (!control?.closest('main, aside')) return null

  return { tag: control.tagName, href: control.getAttribute('href'), name: nameOf(control) }
}

const nameOf = (control: Element) => control.getAttribute('aria-label') ?? control.textContent ?? ''

/** The control itself, or another one that leads to the same issue or book, such as one whose name has another page now. */
function findControl(opener: Opener | null, readerPath: string): HTMLElement | null {
  const controls = [...document.querySelectorAll<HTMLElement>('main :is(a[href], button), aside :is(a[href], button)')]
  const same = opener && controls.filter(control => control.tagName === opener.tag && control.getAttribute('href') === opener.href)
  const leadsThere = (control: HTMLElement) => control.getAttribute('href')?.split('?')[0] === readerPath

  return same?.find(control => nameOf(control) === opener?.name)
    ?? (opener?.href ? same?.[0] : undefined)
    ?? controls.find(leadsThere)
    ?? null
}

/**
 * Gives the focus back to the card or button that opened an issue or a book, once the reader is closed. The page behind
 * the reader is built anew, so the control is found by its address and name. Until it is there, and for good where it
 * is gone, as the card of an issue that is finished, the heading of the page has the focus.
 */
export function useFocusBehindReader(): void {
  const { pathname } = useLocation()
  const opener = useRef<Opener | null>(null)
  const closedReader = useRef<string | null>(null)

  useEffect(() => {
    // The address changes before the page does, so what the reader gives the focus to leaves the opener alone.
    const remember = ({ target }: Event) => {
      if (!isReaderPath(window.location.pathname)) opener.current = openerOf(target) ?? opener.current
    }
    document.addEventListener('focusin', remember)
    // Safari gives no focus to a link that is pressed.
    document.addEventListener('click', remember, { capture: true })

    return () => {
      document.removeEventListener('focusin', remember)
      document.removeEventListener('click', remember, { capture: true })
    }
  }, [])

  useEffect(() => {
    if (isReaderPath(pathname)) {
      closedReader.current = pathname
      return
    }
    const readerPath = closedReader.current
    closedReader.current = null
    if (readerPath === null) return

    const sought = opener.current
    let heading: HTMLElement | null = null
    const giveBack = () => {
      const { activeElement } = document
      // The link past the navigation led to the main area, which says no more of a place than the body does.
      if (activeElement && !activeElement.matches('body, main') && activeElement !== heading) return true
      const control = findControl(sought, readerPath)
      if (!control && !heading) {
        heading = pageHeading()
        heading?.focus({ preventScroll: true })
      }
      control?.focus()

      return control !== null
    }
    if (giveBack()) return
    const watch = new MutationObserver(() => { if (giveBack()) watch.disconnect() })
    watch.observe(document.body, { childList: true, subtree: true })
    const giveUp = () => watch.disconnect()
    const timer = setTimeout(giveUp, PATIENCE_MS)
    // Whoever does something else meanwhile keeps their place.
    const events = ['pointerdown', 'keydown', 'wheel'] as const
    for (const event of events) document.addEventListener(event, giveUp, { capture: true, passive: true })

    return () => {
      giveUp()
      clearTimeout(timer)
      for (const event of events) document.removeEventListener(event, giveUp, { capture: true })
    }
  }, [pathname])
}
