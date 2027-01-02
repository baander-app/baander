import { useRef, type RefObject } from 'react'
import { useHasBeenSeen } from './use-has-been-seen'
import { useImageBlob } from './use-image-blob'

/**
 * The bytes of an authenticated image, asked for once `element` is on the screen or close to it.
 * An address outside the API is answered as it is.
 */
export function useVisibleImageBlob<T extends Element>(source?: string | null): { element: RefObject<T | null>; src: string | null } {
  const element = useRef<T>(null)
  const managedSource = source?.startsWith('/api/') ? source : null
  const requestedSource = useHasBeenSeen(element, managedSource) ? managedSource : null
  const { src } = useImageBlob(requestedSource)

  return { element, src: managedSource ? (requestedSource ? src : null) : source ?? null }
}
