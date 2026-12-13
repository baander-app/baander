import styled from 'styled-components'
import { Users } from 'lucide-react'
import type { PartySessionResourceKind } from '@/shared/api-client/gen/endpoints'
import { Badge } from '@/shared/components/ui/badge'
import { Button } from '@/shared/components/ui/button'
import { useTranslation } from '@/shared/i18n'
import { usePartyJoinRequests } from '../hooks/use-party-join-requests'
import { usePartyViewOpen } from '../hooks/use-party-view'
import { partyMembers } from '../party-state'
import { openPartyView } from '../services/party-view'
import { usePartyStore } from '../stores/party-store'

const RequestCount = styled(Badge)`
  min-width: 1.25rem;
  justify-content: center;
`

interface PartyChipProps {
  /** Shows the chip only for a party of this kind: on the footer console for a jam, on the video controls for a watch party. */
  kind?: PartySessionResourceKind
  className?: string
}

/**
 * While the party is not on screen, a chip with the member count reopens it. For the host it
 * also counts the pending requests to join, so a request never waits unseen.
 */
export function PartyChip({ kind, className }: PartyChipProps) {
  const { t } = useTranslation()
  const party = usePartyStore(state => state.party)
  const viewOpen = usePartyViewOpen()
  const requests = usePartyJoinRequests()
  if (party === null || viewOpen || (kind !== undefined && party.kind !== kind)) {
    return null
  }

  const members = partyMembers(party).length
  const label = [
    t('party.chip.open'),
    t('party.chip.members', { count: members }),
    ...(requests.length > 0 ? [t('party.chip.requests', { count: requests.length })] : []),
  ].join(', ')

  return (
    <Button className={className} size="sm" variant="outline" aria-label={label} onClick={openPartyView}>
      <Users />
      <span aria-hidden="true">{members}</span>
      {requests.length > 0 && <RequestCount aria-hidden="true">{requests.length}</RequestCount>}
    </Button>
  )
}
