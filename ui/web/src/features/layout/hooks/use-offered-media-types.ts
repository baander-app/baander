import { useEffect, useMemo } from 'react'
import { useLocation, useNavigate } from 'react-router-dom'
import type { LibraryType } from '@/features/library/api/library-api'
import { useLibraries } from '@/features/library/hooks/use-libraries'
import { mediaAt, MEDIA_ROUTES, MEDIA_TYPES, useMediaModeStore, type MediaType } from '../stores/media-mode-store'

/** The type of library that a media type needs. The others are offered to everybody. */
const NEEDED_LIBRARIES: Partial<Record<MediaType, LibraryType>> = {
  podcasts: 'podcast',
  audiobooks: 'audiobook',
  ebooks: 'publication',
}

/** Whether the member can open a library for the media type, or undefined while the server has not answered. */
function useIsOffered(): (type: MediaType) => boolean | undefined {
  const { data: libraries } = useLibraries()

  return (type) => {
    const needed = NEEDED_LIBRARIES[type]
    return needed === undefined ? true : libraries?.some((library) => library.type === needed)
  }
}

/**
 * The media types that the app offers the member. Until the libraries are known, one that needs a
 * library is offered only to a member who left the app there.
 */
export function useOfferedMediaTypes(): MediaType[] {
  const activeMedia = useMediaModeStore((state) => state.activeMedia)
  const isOffered = useIsOffered()
  const offered = MEDIA_TYPES.filter((type) => isOffered(type) ?? type === activeMedia).join()

  // The same list as long as it has the same types, for effects that depend on it.
  return useMemo(() => offered.split(',') as MediaType[], [offered])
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
