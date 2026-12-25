import { useMutation, useQueryClient } from '@tanstack/react-query'
import {
  deleteAppKeyRevoke,
  getGetAppKeyListQueryKey,
  postAppKeyCreate,
  useGetAppKeyList,
  type CreateAppKeyRequest,
} from '@/shared/api-client/gen/endpoints'
import { useLiveCoordinator } from '@/shared/live/context'
import { bindOwnershipToSignal, capturePrincipal } from '@/shared/live/ownership'

/** The server shows a key once, so its answer must arrive also when the member's access changes meanwhile. */
const OWN_WRITE = { meta: { outlivesAccessChange: true } }

/** The signed-in member's app keys, newest first. */
export function useAppKeys() {
  return useGetAppKeyList({ query: { select: response => response.data } })
}

/** Reads the list again behind a change, also after a failure: a 404 or 409 means the list is out of date. */
function useAppKeyChange() {
  const queryClient = useQueryClient()
  const coordinator = useLiveCoordinator()

  return async <T,>(change: (request: { signal: AbortSignal }) => Promise<T>): Promise<T> => {
    const { signal } = new AbortController()
    bindOwnershipToSignal(signal, capturePrincipal())
    const release = coordinator?.beginMutation(['account'])
    try {
      return await change({ signal })
    } finally {
      if (release) release()
      else await queryClient.invalidateQueries({ queryKey: getGetAppKeyListQueryKey() })
    }
  }
}

/**
 * The answer carries the key, which the server returns once. `gcTime: 0` drops the finished
 * mutation, and with it the key, as soon as no component observes it, and the list is read again
 * instead of updated from the answer, so the key never enters the query cache.
 */
export function useCreateAppKey() {
  const change = useAppKeyChange()

  return useMutation({
    ...OWN_WRITE,
    mutationFn: (key: CreateAppKeyRequest) => change(async request => (await postAppKeyCreate(key, request)).data),
    gcTime: 0,
  })
}

export function useRevokeAppKey() {
  const change = useAppKeyChange()

  return useMutation({
    ...OWN_WRITE,
    mutationFn: (publicId: string) => change(request => deleteAppKeyRevoke(publicId, request)),
  })
}
