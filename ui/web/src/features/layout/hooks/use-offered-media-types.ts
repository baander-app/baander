import { useEffect } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import { useLibraries } from '@/features/library/hooks/use-libraries'
import { mediaAt, MEDIA_ROUTES, MEDIA_TYPES, useMediaModeStore, type MediaType } from '../stores/media-mode-store'

/** Whether the member can open a library of publications, or undefined while the server has not answered. */
function useHasPublications(): boolean | undefined {
  const { data: libraries } = useLibraries()

  return libraries?.some((library) => library.type === 'publication')
}

/**
 * The media types that the app offers the member. Reading needs a library of its own; until the
 * libraries are known it is offered only to a member who left the app there.
 */
export function useOfferedMediaTypes(): MediaType[] {
  const wasReading = useMediaModeStore((state) => state.activeMedia === 'ebooks')
  const offersReading = useHasPublications() ?? wasReading

  return offersReading ? MEDIA_TYPES : MEDIA_TYPES.filter((type) => type !== 'ebooks')
}

/** Leads a member whose last library of publications is gone from Reading to the first media type. */
export function useReadingExit(): void {
  const hasPublications = useHasPublications()
  const reading = useMediaModeStore((state) => state.activeMedia === 'ebooks')
  const setActiveMedia = useMediaModeStore((state) => state.setActiveMedia)
  const { pathname } = useLocation()
  const navigate = useNavigate()

  useEffect(() => {
    if (hasPublications !== false || !reading) return
    const [first] = MEDIA_TYPES
    setActiveMedia(first)
    if (mediaAt(pathname) === 'ebooks') navigate(MEDIA_ROUTES[first], { replace: true })
  }, [hasPublications, reading, setActiveMedia, pathname, navigate])
}
