import { useIsMutating, useMutation, useQuery, useQueryClient, type QueryClient } from '@tanstack/react-query'
import { toast } from 'sonner'
import {
  deleteAlbumLove,
  deleteArtistLove,
  deleteSongLove,
  getAlbumLoveState,
  getArtistLoveState,
  getGetAlbumLoveStateQueryKey,
  getGetArtistLoveStateQueryKey,
  getGetSongLoveStateQueryKey,
  getSongLoveState,
  setAlbumLove,
  setArtistLove,
  setSongLove,
} from '@/shared/api-client/gen/endpoints'
import { captureOwnership, isCurrentOwnership } from '@/shared/live/ownership'

export type LoveKind = 'song' | 'album' | 'artist'

interface LoveClient {
  stateKey: (publicId: string) => readonly unknown[]
  readState: (publicId: string, signal: AbortSignal) => Promise<{ data: Record<string, boolean> }>
  set: (publicId: string) => Promise<unknown>
  remove: (publicId: string) => Promise<unknown>
}

const LOVE_CLIENTS: Record<LoveKind, LoveClient> = {
  song: {
    stateKey: publicId => getGetSongLoveStateQueryKey({ songIds: publicId }),
    readState: (publicId, signal) => getSongLoveState({ songIds: publicId }, { signal }),
    set: publicId => setSongLove(publicId),
    remove: publicId => deleteSongLove(publicId),
  },
  album: {
    stateKey: publicId => getGetAlbumLoveStateQueryKey({ albumIds: publicId }),
    readState: (publicId, signal) => getAlbumLoveState({ albumIds: publicId }, { signal }),
    set: publicId => setAlbumLove(publicId),
    remove: publicId => deleteAlbumLove(publicId),
  },
  artist: {
    stateKey: publicId => getGetArtistLoveStateQueryKey({ artistIds: publicId }),
    readState: (publicId, signal) => getArtistLoveState({ artistIds: publicId }, { signal }),
    set: publicId => setArtistLove(publicId),
    remove: publicId => deleteArtistLove(publicId),
  },
}

const MUSIC_LOVE_PATH = /^\/api\/user\/(?:songs|albums|artists)\/loved(?:\/state)?$/

/** Refreshes the music Favorites lists, their love states and the play history, which reports a song's love. */
function invalidateLoveViews(client: QueryClient) {
  return client.invalidateQueries({
    predicate: ({ queryKey: [path] }) => typeof path === 'string' && (
      MUSIC_LOVE_PATH.test(path)
      || path === '/api/activity/history'
    ),
  })
}

/**
 * Reads whether the member loves a song, album or artist and toggles it. Every caller for one item
 * shares the state query and the write, so a header toggle stays disabled while a menu's write runs.
 */
export function useLoveActions(kind: LoveKind, publicId: string) {
  const queryClient = useQueryClient()
  const client = LOVE_CLIENTS[kind]
  const mutationKey = ['love', kind, publicId]
  const state = useQuery({
    queryKey: client.stateKey(publicId),
    queryFn: ({ signal }) => client.readState(publicId, signal),
    select: ({ data }) => data[publicId] ?? false,
    enabled: publicId !== '',
  })
  const writing = useIsMutating({ mutationKey }) > 0
  const write = useMutation({
    mutationKey,
    mutationFn: async (love: boolean) => {
      const owner = captureOwnership()
      await (love ? client.set(publicId) : client.remove(publicId))
      if (isCurrentOwnership(owner)) await invalidateLoveViews(queryClient)
    },
  })

  function toggle() {
    if (state.data === undefined) return
    const owner = captureOwnership()
    write.mutateAsync(!state.data).catch(() => {
      if (isCurrentOwnership(owner)) toast.error('Could not update Favorites. Try again.')
    })
  }

  return {
    loved: state.data,
    label: state.isError
      ? 'Favorite status unavailable'
      : state.data ? 'Remove from Favorites' : 'Add to Favorites',
    disabled: writing || state.data === undefined,
    toggle,
  }
}
