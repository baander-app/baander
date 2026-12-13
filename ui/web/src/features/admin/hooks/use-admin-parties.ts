import { useMutation } from '@tanstack/react-query'
import {
  deleteAdminPartiesEnd,
  deleteAdminPartiesRemoveMember,
  getGetAdminPartiesListQueryKey,
  useGetAdminPartiesList,
} from '@/shared/api-client/gen/endpoints'
import type { LiveFamily } from '@/shared/live/protocol'
import { useAdminMutationTools } from './use-admin-mutation'

/** The live family whose descriptor samples the running-party list. */
const PARTY_OVERSIGHT_FAMILIES: readonly LiveFamily[] = ['admin-runtime']

/** Every running party, as a super admin oversees it without joining it. */
export function useAdminParties() {
  return useGetAdminPartiesList({
    query: {
      select: (response) => response.data ?? [],
    },
  })
}

export interface RemovePartyMember {
  partyId: string
  userId: string
}

/** Ends a party as an administrator. The list refreshes whether or not the end succeeds, so a party that is already gone drops out. */
export function useEndParty() {
  const live = useAdminMutationTools(PARTY_OVERSIGHT_FAMILIES)

  return useMutation({
    mutationFn: (partyId: string) => live.run(() => deleteAdminPartiesEnd(partyId)),
    onSettled: () => live.invalidate(getGetAdminPartiesListQueryKey()),
  })
}

/** Removes a member as an administrator, which also bars them from the party. */
export function useRemovePartyMember() {
  const live = useAdminMutationTools(PARTY_OVERSIGHT_FAMILIES)

  return useMutation({
    mutationFn: ({ partyId, userId }: RemovePartyMember) =>
      live.run(() => deleteAdminPartiesRemoveMember(partyId, userId)),
    onSettled: () => live.invalidate(getGetAdminPartiesListQueryKey()),
  })
}
