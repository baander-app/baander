import { useMemo, useSyncExternalStore } from 'react'
import { useQuery, useQueryClient } from '@tanstack/react-query'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { captureOwnership, isCurrentOwnership, subscribeOwnership, type OwnershipStamp } from '@/shared/live/ownership'

export interface UseImageBlobResult {
  src: string | null
  isLoading: boolean
}

async function sameBytes(first: Blob, second: Blob, signal: AbortSignal): Promise<boolean> {
  if (first.size !== second.size || first.type !== second.type) return false
  const [left, right] = await Promise.all([first.arrayBuffer(), second.arrayBuffer()])
  if (signal.aborted) return false
  if (left.byteLength !== right.byteLength) return false
  const a = new Uint8Array(left)
  const b = new Uint8Array(right)
  for (let index = 0; index < a.length; index++) {
    if (a[index] !== b[index]) return false
  }
  return true
}

/** Authenticated bytes are shared; each renderer owns and releases its own object URL. */
export function useAuthenticatedImage(imageUrl?: string | null) {
  const source = imageUrl || null
  const ownership = useSyncExternalStore(subscribeOwnership, captureOwnership)
  const queryClient = useQueryClient()
  const query = useQuery({
    queryKey: ['catalog', 'binary-image', source, ownership.generation],
    enabled: source !== null,
    gcTime: 0,
    queryFn: async ({ signal }) => {
      if (!source) return null
      try {
        const response = await AXIOS_INSTANCE.get<Blob>(source, { responseType: 'blob', signal })
        const next = response.data
        const previous = queryClient.getQueryData<Blob | null>(['catalog', 'binary-image', source, ownership.generation])
        if (previous instanceof Blob && next instanceof Blob && await sameBytes(previous, next, signal)) {
          return previous
        }
        return next
      } catch (error) {
        const status = (error as { response?: { status?: number } } | null)?.response?.status
        if (status === 404) return null
        throw error
      }
    },
  })
  const revoked = [query.error, query.failureReason].some(error => {
    const status = (error as { response?: { status?: number } } | null)?.response?.status
    return status === 401 || status === 403
  })
  return { blob: revoked ? null : query.data ?? null, isLoading: source !== null && query.isPending, source, ownership }
}

function createImageSource(blob: Blob | null, source: string | null, ownership: OwnershipStamp) {
  let src: string | null = null
  return {
    getSnapshot: () => isCurrentOwnership(ownership) ? src : null,
    subscribe: (notify: () => void) => {
      if (!blob || !source) return () => undefined
      src = URL.createObjectURL(blob)
      notify()
      return () => {
        if (src) URL.revokeObjectURL(src)
        src = null
      }
    },
  }
}

export function useImageBlob(imageUrl?: string | null): UseImageBlobResult {
  const { blob, isLoading, source, ownership } = useAuthenticatedImage(imageUrl)
  const image = useMemo(() => createImageSource(blob, source, ownership), [blob, source, ownership])
  const src = useSyncExternalStore(image.subscribe, image.getSnapshot)
  return { src, isLoading }
}
