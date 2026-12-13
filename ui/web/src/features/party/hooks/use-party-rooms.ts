import { useCallback } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import {
  getGetPartyRoomIndexQueryKey,
  useGetPartyRoomIndex,
  type GetPartyRoomIndex200,
  type PartyRoomResource,
} from '@/shared/api-client/gen/endpoints'

const NO_ROOMS: PartyRoomResource[] = []

function rooms(response: GetPartyRoomIndex200): PartyRoomResource[] {
  return response.data ?? NO_ROOMS
}

/** The party rooms the signed-in user owns, the oldest first; read only while `enabled`. */
export function usePartyRooms(enabled = true) {
  return useGetPartyRoomIndex({
    query: {
      enabled,
      retry: false,
      select: rooms,
    },
  })
}

/** Reads the user's rooms again, after a change to one of them. */
export function useRereadPartyRooms(): () => Promise<void> {
  const queryClient = useQueryClient()
  return useCallback(() => queryClient.invalidateQueries({
    queryKey: getGetPartyRoomIndexQueryKey(),
  }), [queryClient])
}
