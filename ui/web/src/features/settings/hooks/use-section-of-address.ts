import { useEffect, useRef } from 'react'
import { useLocation } from 'react-router-dom'

/** How long the settings above a section may still load and push it down. */
const SETTLING_MS = 3_000
/** What a member scrolls with. A press on a setting is none of it, and the setting then stays under the pointer. */
const WAYS_TO_SCROLL = ['wheel', 'touchmove', 'keydown'] as const
const SPACE_ABOVE_PX = 8

/**
 * Brings a section into view when the address names it, with the focus on its heading. It follows the heading while
 * the settings above it load, until the member scrolls.
 */
export function useSectionOfAddress(section: string) {
  const heading = useRef<HTMLHeadingElement>(null)
  const { hash, key } = useLocation()

  useEffect(() => {
    const target = heading.current
    const settings = target?.parentElement?.parentElement
    const scroller = settings?.parentElement
    if (hash !== `#${section}` || !target || !settings || !scroller) return undefined
    target.focus({ preventScroll: true })
    // `scrollIntoView()` would move the whole application, whose document is a little higher than the window.
    const follow = new ResizeObserver(() => {
      scroller.scrollTop += target.getBoundingClientRect().top - scroller.getBoundingClientRect().top - SPACE_ABOVE_PX
    })
    const listening = new AbortController()
    const stop = () => {
      clearTimeout(settled)
      follow.disconnect()
      listening.abort()
    }
    const settled = setTimeout(stop, SETTLING_MS)
    // The first call comes at once, before anything has changed its size.
    follow.observe(settings)
    const options = { capture: true, passive: true, signal: listening.signal }
    WAYS_TO_SCROLL.forEach(way => window.addEventListener(way, stop, options))
    scroller.addEventListener('pointerdown', ({ target: pressed }) => {
      // The scrollbar belongs to the element that scrolls.
      if (pressed === scroller) stop()
    }, options)

    return stop
  }, [hash, key, section])

  return heading
}
