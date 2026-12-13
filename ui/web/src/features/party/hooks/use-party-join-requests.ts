import { useAuthStore } from '@/features/auth/stores/auth-store'
import {
  useGetPartyJoinRequestIndex,
  type PartyJoinRequestResource,
} from '@/shared/api-client/gen/endpoints'
import { usePartyStore } from '../stores/party-store'

const NONE: PartyJoinRequestResource[] = []

/**
 * The pending requests to join the followed party, for its host; none for anyone else. The
 * party announcer reads them again when the host's socket hears a request or a withdrawal.
 */
export function usePartyJoinRequests(): PartyJoinRequestResource[] {
  const me = useAuthStore(state => state.user?.publicId ?? null)
  const sessionId = usePartyStore(state => state.party?.publicId ?? null)
  const hosting = usePartyStore(state => me !== null
    && state.party !== null
    && state.party.isActive
    && state.party.hostUserId === me)
  const requests = useGetPartyJoinRequestIndex(sessionId ?? '', {
    query: {
      enabled: hosting && sessionId !== null,
    },
  })
  return hosting ? requests.data?.data ?? NONE : NONE
}
