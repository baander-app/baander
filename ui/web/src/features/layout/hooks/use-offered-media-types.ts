import { useEffect, useMemo } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import type { LibraryType } from '@/features/library/api/library-api'
import { useLibraries } from '@/features/library/hooks/use-libraries'
import { mediaAt, MEDIA_ROUTES, MEDIA_TYPES, useMediaModeStore, type MediaType } from '../stores/media-mode-store'

/** The types of library of which a media type needs one. The others are offered to everybody. */
const NEEDED_LIBRARIES: Partial<Record<MediaType, readonly LibraryType[]>> = {
  podcasts: ['podcast'],
  audiobooks: ['audiobook'],
  ebooks: ['publication', 'book'],
}

/** Whether the member can open a library for the media type, or undefined while the server has not answered. */
function useIsOffered(): (type: MediaType) => boolean | undefined {
  const { data: libraries } = useLibraries()

  return (type) => {
    const needed = NEEDED_LIBRARIES[type]
    return needed === undefined ? true : libraries?.some((library) => needed.includes(library.type))
  }
}

/**
 * The media types that the app offers the member. Until the libraries are known, one that needs a
 * library is offered when it was the last time, or when the member left the app there. Buttons that
 * come later would push the others away from under the pointer.
 */
export function useOfferedMediaTypes(): MediaType[] {
  const activeMedia = useMediaModeStore((state) => state.activeMedia)
  const lastOffered = useMediaModeStore((state) => state.lastOffered)
  const isOffered = useIsOffered()
  const offered = MEDIA_TYPES
    .filter((type) => isOffered(type) ?? (type === activeMedia || lastOffered.includes(type)))
    .join()

  // The same list as long as it has the same types, for effects that depend on it.
  return useMemo(() => offered.split(',') as MediaType[], [offered])
}

/** Keeps what the server offers for the next start of the app. */
export function useRememberedMediaTypes(): void {
  const isOffered = useIsOffered()
  const answered = MEDIA_TYPES.every((type) => isOffered(type) !== undefined)
  const offered = useOfferedMediaTypes()
  const setLastOffered = useMediaModeStore((state) => state.setLastOffered)

  useEffect(() => {
    if (answered) setLastOffered(offered)
  }, [answered, offered, setLastOffered])
}

/** Leads a member whose last library of the open media type is gone to the first media type. */
export function useMediaTypeExit(): void {
  const activeMedia = useMediaModeStore((state) => state.activeMedia)
  const setActiveMedia = useMediaModeStore((state) => state.setActiveMedia)
  const isGone = useIsOffered()(activeMedia) === false
  const { pathname } = useLocation()
  const navigate = useNavigate()

  useEffect(() => {
    if (!isGone) return
    const [first] = MEDIA_TYPES
    setActiveMedia(first)
    if (mediaAt(pathname) === activeMedia) navigate(MEDIA_ROUTES[first], { replace: true })
  }, [isGone, activeMedia, setActiveMedia, pathname, navigate])
}
