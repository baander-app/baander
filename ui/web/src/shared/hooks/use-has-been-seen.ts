import { useEffect, useState, type RefObject } from 'react'

/**
 * Whether an element has been on the screen or close to it since it stands for `subject`. Without an observer in the
 * browser it always has.
 *
 * @param subject what is loaded once the element is seen, or null for nothing
 */
export function useHasBeenSeen<T extends Element>(element: RefObject<T | null>, subject: string | null): boolean {
  const [seen, setSeen] = useState<string | null>(null)

  useEffect(() => {
    const target = element.current
    if (!target || !subject || typeof IntersectionObserver === 'undefined') return
    let active = true
    const observer = new IntersectionObserver(entries => {
      if (active && entries.some(entry => entry.target === target && entry.isIntersecting
        && entry.boundingClientRect.width > 0 && entry.boundingClientRect.height > 0)) {
        active = false
        setSeen(subject)
        observer.disconnect()
      }
    }, { rootMargin: '200px' })
    observer.observe(target)
    return () => {
      active = false
      observer.disconnect()
    }
  }, [element, subject])

  return subject !== null && (seen === subject || typeof IntersectionObserver === 'undefined')
}
