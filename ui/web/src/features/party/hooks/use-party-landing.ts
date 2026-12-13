import { useNavigate } from 'react-router-dom'
import { partyRoute } from '../party-route'
import type { PartyKind } from '../services/party-entry'
import { openPartyView } from '../services/party-view'

/**
 * Takes the user to the party they have just started or joined, with the party open beside it: a
 * watch party plays on its stage, and a jam plays beside the page the user is on.
 */
export function usePartyLanding(): (kind: PartyKind, partyId: string) => void {
  const navigate = useNavigate()
  return (kind, partyId) => {
    if (kind === 'watch_party') {
      navigate(partyRoute(partyId))
    }
    openPartyView()
  }
}
