import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { apiPath } from '@/shared/api-client/api-path'

export const LIBRARY_TYPES = ['music', 'podcast', 'audiobook', 'movie', 'tv_show', 'publication', 'book'] as const
export type LibraryType = (typeof LIBRARY_TYPES)[number]

export const LIBRARY_TYPE_LABELS: Record<LibraryType, string> = {
  music: 'Music',
  podcast: 'Podcast',
  audiobook: 'Audiobook',
  movie: 'Movie',
  tv_show: 'TV show',
  publication: 'Magazines, newspapers and comics',
  book: 'Books',
}

export interface Library {
  publicId: string
  name: string
  slug: string
  /** Filesystem path of the library root; only administrators receive it. */
  path?: string
  type: LibraryType
  /** Whether the server gets the files itself, as those of podcasts from their feeds, and keeps them in a folder of its own. */
  kept: boolean
  sortOrder: number
  lastScan: string | null
  scanStatus: 'scanning' | 'completed' | 'failed' | null
  createdAt: string
  updatedAt: string
}

export interface CreateLibraryPayload {
  name: string
  /** Required, except for a library that the server keeps, which takes none. */
  path?: string
  type: string
  /** Only for podcasts. */
  kept?: boolean
  sortOrder?: number
  slug?: string | null
}

export interface UpdateLibraryPayload {
  name?: string
  sortOrder?: number
}

export interface LibraryStats {
  songs: number
  albums: number
  artists: number
  genres: number
  totalSize: number
  totalDuration: number
}

export interface PathValidationResult {
  valid: boolean
  error: string | null
  resolvedPath: string | null
  exists: boolean
  readable: boolean
}

export interface ScanAllResult {
  dispatched: number
  skipped: number
}

export async function getLibraries(type?: string, signal?: AbortSignal): Promise<Library[]> {
  const params = type ? { type } : undefined
  const { data } = await AXIOS_INSTANCE.get('/api/libraries', { params, signal })
  return data.data
}

export async function getLibrary(id: string, signal?: AbortSignal): Promise<Library> {
  const { data } = await AXIOS_INSTANCE.get(apiPath`/api/libraries/${id}`, { signal })
  return data.data
}

export async function createLibrary(payload: CreateLibraryPayload): Promise<Library> {
  const { data } = await AXIOS_INSTANCE.post('/api/libraries', payload)
  return data.data
}

export async function updateLibrary(id: string, payload: UpdateLibraryPayload): Promise<Library> {
  const { data } = await AXIOS_INSTANCE.patch(apiPath`/api/libraries/${id}`, payload)
  return data.data
}

export async function deleteLibrary(id: string): Promise<void> {
  await AXIOS_INSTANCE.delete(apiPath`/api/libraries/${id}`)
}

export async function scanLibrary(id: string, options?: { rescan?: boolean }): Promise<Library> {
  const { data } = await AXIOS_INSTANCE.post(apiPath`/api/libraries/${id}/scan`, {
    rescan: options?.rescan ?? false,
  })
  return data.data
}

export async function getLibraryStats(id: string, signal?: AbortSignal): Promise<LibraryStats> {
  const { data } = await AXIOS_INSTANCE.get(apiPath`/api/libraries/${id}/stats`, { signal })
  return data.data
}

export async function validatePath(path: string): Promise<PathValidationResult> {
  const { data } = await AXIOS_INSTANCE.post('/api/libraries/validate-path', { path })
  return data.data
}

export async function scanAllLibraries(): Promise<ScanAllResult> {
  const { data } = await AXIOS_INSTANCE.post('/api/libraries/scan-all')
  return data.data
}
