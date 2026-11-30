import { useSyncExternalStore } from 'react'
import { useQuery } from '@tanstack/react-query'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { MovieResource } from '@/shared/api-client/gen/endpoints'
import { captureOwnership, subscribeOwnership } from '@/shared/live/ownership'

export interface MoviePageMeta {
  current_page: number
  last_page: number
  total: number
  per_page: number
}

export interface MoviePageResponse<T> {
  data: T[]
  meta: MoviePageMeta
}

export interface MovieGenreGroup {
  slug: string
  name: string
  count: number
  posterUrl?: string | null
}

export interface MovieFranchiseGroup {
  collectionId: number
  name: string
  count: number
  posterUrl?: string | null
}

export interface PersonalMovieCollection {
  publicId: string
  name: string
  revision: number
  count: number
  posterUrl?: string | null
}

export interface PersonalMovieCollectionDetail extends PersonalMovieCollection {
  movies: MovieResource[]
}

export interface MovieDiscovery {
  featured: MovieResource | null
  recentlyAdded: MovieResource[]
  genres: MovieGenreGroup[]
  franchises: MovieFranchiseGroup[]
}

export interface MovieFranchiseDetail extends MovieFranchiseGroup {
  movies: MovieResource[]
}

export function useMovieRead<T>(path: string, params: Record<string, string | number> = {}) {
  const ownership = useSyncExternalStore(subscribeOwnership, captureOwnership)
  return useQuery({
    queryKey: [path, params, ownership.generation],
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<T>(path, { params, signal })
      return response.data
    },
  })
}
