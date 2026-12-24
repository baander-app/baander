import * as generated from '@/shared/api-client/gen/endpoints'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { getGetPlaylistShowQueryKey } from '@/shared/api-client/gen/endpoints'
import { useMutation, useQueryClient } from '@tanstack/react-query'
import { useLiveCoordinator } from '@/shared/live/context'
import { assertCurrentOwnership, bindOwnershipToSignal, capturePrincipal, isCurrentOwnership } from '@/shared/live/ownership'
import { invalidatePlaylistQueries } from '../lib/playlist-queries'

/** Creating, sharing or leaving a playlist changes the viewer's access, often before the answer is handled. */
const OWN_WRITE = { meta: { outlivesAccessChange: true } }

function usePlaylistOperation() {
  const coordinator = useLiveCoordinator()
  const client = useQueryClient()
  return async <T,>(operation: (request: { signal: AbortSignal }) => Promise<T>, forgetId?: string): Promise<T> => {
    const owner = capturePrincipal()
    const { signal } = new AbortController()
    bindOwnershipToSignal(signal, owner)
    const release = coordinator?.beginMutation(['playlists'])
    try {
      const result = await operation({ signal })
      assertCurrentOwnership(owner)
      if (forgetId) client.removeQueries({ queryKey: getGetPlaylistShowQueryKey(forgetId) })
      return result
    } finally {
      release?.()
      if (!coordinator && isCurrentOwnership(owner)) await invalidatePlaylistQueries(client)
    }
  }
}

export function usePostPlaylistStore(options?: Parameters<typeof generated.usePostPlaylistStore>[0]) {
  const run = usePlaylistOperation()
  return generated.usePostPlaylistStore({
    ...options,
    mutation: {
      ...options?.mutation,
      ...OWN_WRITE,
      mutationFn: ({ data }) => run((request) => generated.postPlaylistStore(data, { ...options?.request, ...request })),
    },
  })
}

export function useDeletePlaylistDestroy(options?: Parameters<typeof generated.useDeletePlaylistDestroy>[0]) {
  const run = usePlaylistOperation()
  return generated.useDeletePlaylistDestroy({
    ...options,
    mutation: {
      ...options?.mutation,
      ...OWN_WRITE,
      mutationFn: ({ publicId }) => run((request) => generated.deletePlaylistDestroy(publicId, { ...options?.request, ...request })),
    },
  })
}

interface AddSongsVariables {
  publicId: string
  songIds: readonly string[]
  /** Called after each song with the number added so far. */
  onAdded?: (count: number) => void
}

/** Adds the songs in order, one request each, and stops at the first one that is refused. */
export function useAddSongsToPlaylist() {
  const run = usePlaylistOperation()
  return useMutation({
    ...OWN_WRITE,
    mutationFn: ({ publicId, songIds, onAdded }: AddSongsVariables) => run(async (request) => {
      for (const [index, songId] of songIds.entries()) {
        await generated.postPlaylistAddSong(publicId, { songId }, request)
        onAdded?.(index + 1)
      }
    }),
  })
}

export function useDeletePlaylistRemoveSong(options?: Parameters<typeof generated.useDeletePlaylistRemoveSong>[0]) {
  const run = usePlaylistOperation()
  return generated.useDeletePlaylistRemoveSong({
    ...options,
    mutation: {
      ...options?.mutation,
      ...OWN_WRITE,
      mutationFn: ({ publicId, songId }) => run((request) => generated.deletePlaylistRemoveSong(publicId, songId, { ...options?.request, ...request })),
    },
  })
}

export function usePostPlaylistReorder(options?: Parameters<typeof generated.usePostPlaylistReorder>[0]) {
  const run = usePlaylistOperation()
  return generated.usePostPlaylistReorder({
    ...options,
    mutation: {
      ...options?.mutation,
      ...OWN_WRITE,
      mutationFn: ({ publicId, data }) => run((request) => generated.postPlaylistReorder(publicId, data, { ...options?.request, ...request })),
    },
  })
}

export function usePatchPlaylistUpdate(options?: Parameters<typeof generated.usePatchPlaylistUpdate>[0]) {
  const run = usePlaylistOperation()
  return generated.usePatchPlaylistUpdate({
    ...options,
    mutation: {
      ...options?.mutation,
      ...OWN_WRITE,
      mutationFn: ({ publicId, data }) => run((request) => generated.patchPlaylistUpdate(publicId, data, { ...options?.request, ...request })),
    },
  })
}

export function usePutPlaylistAddCollaborator(options?: Parameters<typeof generated.usePutPlaylistAddCollaborator>[0]) {
  const run = usePlaylistOperation()
  return generated.usePutPlaylistAddCollaborator({
    ...options,
    mutation: {
      ...options?.mutation,
      ...OWN_WRITE,
      mutationFn: ({ publicId, userPublicId }) => run((request) => generated.putPlaylistAddCollaborator(publicId, userPublicId, { ...options?.request, ...request })),
    },
  })
}

export function useDeletePlaylistRemoveCollaborator(options?: Parameters<typeof generated.useDeletePlaylistRemoveCollaborator>[0]) {
  const run = usePlaylistOperation()
  return generated.useDeletePlaylistRemoveCollaborator({
    ...options,
    mutation: {
      ...options?.mutation,
      ...OWN_WRITE,
      mutationFn: ({ publicId, userPublicId }) => run(
        (request) => generated.deletePlaylistRemoveCollaborator(publicId, userPublicId, { ...options?.request, ...request }),
        userPublicId === useAuthStore.getState().user?.publicId ? publicId : undefined,
      ),
    },
  })
}
