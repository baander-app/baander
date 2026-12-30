import { withNoopGuard } from '@/shared/stores/with-noop-guard'
import { createSelectiveJSONStorage } from '@/shared/stores/persistence'
import { withStoreDebug } from '@/shared/stores/debug'
import { create } from 'zustand'
import { persist } from 'zustand/middleware'

export type MediaType = 'music' | 'movies' | 'tv' | 'podcasts' | 'audiobooks' | 'concerts' | 'ebooks'

/** In the order of the switcher. */
export const MEDIA_TYPES: MediaType[] = ['music', 'movies', 'tv', 'podcasts', 'audiobooks', 'concerts', 'ebooks']

export const MEDIA_TYPE_LABELS: Record<MediaType, string> = {
  music: 'Music',
  movies: 'Movies',
  tv: 'TV',
  podcasts: 'Podcasts',
  audiobooks: 'Audiobooks',
  concerts: 'Concerts',
  ebooks: 'Reading',
}

/** The home page of each media type; its other pages lie below it. */
export const MEDIA_ROUTES: Record<MediaType, string> = {
  music: '/music',
  movies: '/movies',
  tv: '/tv',
  podcasts: '/podcasts',
  audiobooks: '/audiobooks',
  concerts: '/concerts',
  ebooks: '/reading',
}

/** The media type that the page at `pathname` belongs to. */
export function mediaAt(pathname: string): MediaType | undefined {
  return MEDIA_TYPES.find((type) => pathname === MEDIA_ROUTES[type] || pathname.startsWith(`${MEDIA_ROUTES[type]}/`))
}

interface MediaModeState {
  activeMedia: MediaType
  setActiveMedia: (media: MediaType) => void
  /** What the server offered last, so that the switcher has its length before it answers again. */
  lastOffered: readonly MediaType[]
  setLastOffered: (offered: readonly MediaType[]) => void
}

export const useMediaModeStore = create<MediaModeState>()(
  withStoreDebug('layout.media-mode', persist(
    withNoopGuard((set) => ({
      activeMedia: 'music' as MediaType,
      setActiveMedia: (activeMedia: MediaType) => set({ activeMedia }),
      lastOffered: [] as readonly MediaType[],
      setLastOffered: (lastOffered: readonly MediaType[]) => set({ lastOffered }),
    })),
    {
      name: 'baander-media-mode',
      storage: createSelectiveJSONStorage(),
      version: 1,
      partialize: ({ activeMedia, lastOffered }) => ({ activeMedia, lastOffered }),
    },
  )),
)
