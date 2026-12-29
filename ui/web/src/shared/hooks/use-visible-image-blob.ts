import { useEffect, useRef, useState, type RefObject } from 'react'
import { useImageBlob } from './use-image-blob'

/**
 * The bytes of an authenticated image, asked for once `element` is on the screen or close to it.
 * An address outside the API is answered as it is.
 */
export function useVisibleImageBlob<T extends Element>(source?: string | null): { element: RefObject<T | null>; src: string | null } {
  const element = useRef<T>(null)
  const [visibleSource, setVisibleSource] = useState<string | null>(null)
  const managedSource = source?.startsWith('/api/') ? source : null

  useEffect(() => {
    const target = element.current
    if (!target || !managedSource || typeof IntersectionObserver === 'undefined') return
    let active = true
    const observer = new IntersectionObserver(entries => {
      if (active && entries.some(entry => entry.target === target && entry.isIntersecting
        && entry.boundingClientRect.width > 0 && entry.boundingClientRect.height > 0)) {
        active = false
        setVisibleSource(managedSource)
        observer.disconnect()
      }
    }, { rootMargin: '200px' })
    observer.observe(target)
    return () => {
      active = false
      observer.disconnect()
    }
  }, [managedSource])

  const requestedSource = managedSource && (visibleSource === managedSource || typeof IntersectionObserver === 'undefined')
    ? managedSource
    : null
  const { src } = useImageBlob(requestedSource)

  return { element, src: managedSource ? (requestedSource ? src : null) : source ?? null }
}
