import { useMutation } from '@tanstack/react-query'
import {
  deleteAdminPartyRoomsDelete,
  getGetAdminPartiesListQueryKey,
  getGetAdminPartyRoomsListQueryKey,
  useGetAdminPartyRoomsList,
} from '@/shared/api-client/gen/endpoints'
import type { LiveFamily } from '@/shared/live/protocol'
import { useAdminMutationTools } from './use-admin-mutation'

/** The live family whose descriptors sample the party-room and running-party lists. */
const PARTY_OVERSIGHT_FAMILIES: readonly LiveFamily[] = ['admin-runtime']

/** Every party room, as a super admin oversees it. */
export function useAdminPartyRooms() {
  return useGetAdminPartyRoomsList({
    query: {
      select: (response) => response.data ?? [],
    },
  })
}

/**
 * Deletes a party room as an administrator. Both lists refresh whether or not the delete
 * succeeds: a room already gone drops out, and a party that ran in the room names none.
 */
export function useDeletePartyRoom() {
  const live = useAdminMutationTools(PARTY_OVERSIGHT_FAMILIES)

  return useMutation({
    mutationFn: (roomId: string) => live.run(() => deleteAdminPartyRoomsDelete(roomId)),
    onSettled: () => Promise.all([
      live.invalidate(getGetAdminPartyRoomsListQueryKey()),
      live.invalidate(getGetAdminPartiesListQueryKey()),
    ]),
  })
}
