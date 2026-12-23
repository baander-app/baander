import { useQuery } from '@tanstack/react-query'
import { albumDuplicatesApi } from '../api/album-duplicates-api'

const DUPLICATES_KEY = ['admin-album-duplicates']

/** The groups of a library, or those of one album when it is given. */
export function useAlbumDuplicates(libraryId: string | null, albumId: string | null = null) {
  return useQuery({
    queryKey: [...DUPLICATES_KEY, albumId === null ? { libraryId } : { albumId }],
    queryFn: ({ signal }) =>
      albumId === null
        ? albumDuplicatesApi.getDuplicates(libraryId!, signal)
        : albumDuplicatesApi.getAlbumDuplicates(albumId, signal),
    enabled: libraryId !== null || albumId !== null,
    staleTime: 60_000,
    retry: false,
  })
}
