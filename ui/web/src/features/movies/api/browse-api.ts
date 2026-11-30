import { useQuery } from '@tanstack/react-query'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import type { MovieResource, PersonResource } from '@/shared/api-client/gen/endpoints'

export interface MoviePageMeta {
  current_page: number
  last_page: number
  total: number
  per_page?: number
}

export interface MoviePage {
  data: MovieResource[]
  meta: MoviePageMeta
}

export interface MovieGenre {
  slug: string
  name: string
  count: number
  posterUrl: string | null
}

export interface MovieFranchise {
  collectionId: number
  name: string
  count: number
  posterUrl: string | null
}

export interface MovieCollectionResult {
  publicId: string
  name: string
  revision: number
  count: number
  posterUrl: string | null
}

export interface MovieSearchResponse {
  data: {
    movies: MovieResource[]
    people: PersonResource[]
    franchises: MovieFranchise[]
    collections: MovieCollectionResult[]
  }
}

export interface MovieBrowseCriteria {
  q?: string
  genre?: string
  year?: number
  watched: 'all' | 'watched' | 'unwatched'
  sort: string
  page: number
  limit: number
}

export function useAllMovies(criteria: MovieBrowseCriteria) {
  return useQuery({
    queryKey: ['/api/movies/', criteria],
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<MoviePage>('/api/movies/', { params: criteria, signal })
      return response.data
    },
  })
}

async function readMovieGenrePage(page: number, limit: number, signal: AbortSignal) {
  const response = await AXIOS_INSTANCE.get<{ data: MovieGenre[]; meta: MoviePageMeta }>('/api/movies/genres', {
    params: { page, limit },
    signal,
  })
  return response.data
}

export function useMovieGenres(page = 1, limit = 100) {
  return useQuery({
    queryKey: ['/api/movies/genres', { page, limit }],
    queryFn: ({ signal }) => readMovieGenrePage(page, limit, signal),
  })
}

export function useMovieGenreOptions() {
  return useQuery({
    queryKey: ['/api/movies/genres', 'all'],
    queryFn: async ({ signal }) => {
      const first = await readMovieGenrePage(1, 100, signal)
      const genres = [...first.data]
      for (let page = 2; page <= first.meta.last_page; page++) {
        const next = await readMovieGenrePage(page, 100, signal)
        genres.push(...next.data)
      }
      return genres
    },
  })
}

export function useMoviesSearch(query: string) {
  return useQuery({
    queryKey: ['/api/movies/search', { q: query }],
    enabled: query.trim().length > 0,
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<MovieSearchResponse>('/api/movies/search', {
        params: { q: query },
        signal,
      })
      return response.data
    },
  })
}

export function useMoviePeople(query: string, page: number) {
  return useQuery({
    queryKey: ['/api/movies/search/people', { q: query, page, limit: 50 }],
    queryFn: async ({ signal }) => {
      const response = await AXIOS_INSTANCE.get<{ data: PersonResource[]; meta: MoviePageMeta }>('/api/movies/search/people', {
        params: { q: query, page, limit: 50 },
        signal,
      })
      return response.data
    },
  })
}
