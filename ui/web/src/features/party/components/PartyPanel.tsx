import { useId } from 'react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { useAuthStore } from '@/features/auth/stores/auth-store'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { useParty } from '../hooks/use-party'
import { usePendingAction } from '../hooks/use-pending-action'
import { partyRoomRoute } from '../party-route'
import { hasControl, inReadyCheck, isHost, memberName, partyMembers } from '../party-state'
import { leaveParty } from '../services/party-actions'
import { usePartyViewStore } from '../stores/party-view-store'
import { PartyCountdown } from './PartyCountdown'
import { PartyHostControls } from './PartyHostControls'
import { PartyInvite } from './PartyInvite'
import { PartyJoinRequests } from './PartyJoinRequests'
import { PartyMemberRow } from './PartyMemberRow'
import { PartyPicture } from './PartyPicture'
import { PartyQueue } from './PartyQueue'
import { PartyReadyCheck } from './PartyReadyCheck'
import { PartyRecap } from './PartyRecap'
import { Actions, ErrorText, ItemLine, ItemList, ItemName, Muted, PanelSection, SectionLabel } from './party-styles'

const Panel = styled.div`
  display: flex;
  flex-direction: column;
  gap: var(--space-md);
  min-width: 0;
`

const Header = styled.header`
  display: flex;
  flex-direction: column;
  min-width: 0;
`

const Title = styled.h2`
  margin: 0;
  ${textRole('subtitle')}
  color: var(--color-foreground);
`

const RoomLink = styled(Link)`
  display: flex;
  min-width: 0;
  color: var(--color-foreground);
  text-decoration: none;

  &:hover {
    text-decoration: underline;
  }
`

const Reconnecting = styled.p`
  margin: 0;
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const LoadingRows = styled.div`
  display: flex;
  flex-direction: column;
  gap: 2px;
`

const RowSkeleton = styled(Skeleton)`
  height: 3rem;
  border-radius: var(--radius-md);
`

function LeaveButton({ sessionId }: { sessionId: string }) {
  const { t } = useTranslation()
  const { pending, failed, run } = usePendingAction()

  const leave = () => run(() => leaveParty(sessionId))

  return (
    <>
      <Actions>
        <Button size="sm" variant="ghost" disabled={pending} onClick={leave}>{t('party.leave')}</Button>
      </Actions>
      {failed && <ErrorText role="alert">{t('party.actionFailed')}</ErrorText>}
    </>
  )
}

/**
 * The party in the context panel's party tab and in the party sheet: who is there, the queue and
 * its countdown, and for the host the requests to join and the host's controls. Members never see
 * the host's controls. While the socket reconnects the last state stays, with a note. A watch
 * party's video shows at the top while the member browses away from the stage.
 */
export function PartyPanel() {
  const { t } = useTranslation()
  const peopleId = useId()
  const { sessionId, party, connected } = useParty()
  const recap = usePartyViewStore(state => state.recap)
  const me = useAuthStore(state => state.user?.publicId ?? null)

  if (party === null) {
    if (sessionId === null && recap !== null) {
      return <PartyRecap recap={recap} />
    }
    if (sessionId !== null) {
      return (
        <LoadingRows role="status" aria-busy="true" aria-label={t('party.loading')}>
          <RowSkeleton />
          <RowSkeleton />
          <RowSkeleton />
        </LoadingRows>
      )
    }
    return <Muted>{t('party.noParty')}</Muted>
  }

  const hosting = isHost(party, me)
  const control = hasControl(party, me)
  const readyCheck = inReadyCheck(party)
  const hostName = memberName(party, party.hostUserId)

  return (
    <Panel>
      <PartyPicture />
      <Header>
        <Title>{t(`party.kind.${party.kind}`)}</Title>
        {hostName !== null && (
          <ItemLine>
            <Muted>{t('party.hostedBy')}</Muted>
            <ItemName element="span" textRole="caption" text={hostName} />
          </ItemLine>
        )}
        {party.roomId !== null && party.roomName !== null && (
          <ItemLine>
            <Muted>{t('party.rooms.panel')}</Muted>
            <RoomLink to={partyRoomRoute(party.roomId)}>
              <ItemName element="span" textRole="caption" text={party.roomName} />
            </RoomLink>
          </ItemLine>
        )}
      </Header>

      {!connected && <Reconnecting role="status">{t('party.reconnecting')}</Reconnecting>}

      {hosting && <PartyJoinRequests sessionId={party.publicId} />}
      <PartyCountdown party={party} canControl={control} />
      {readyCheck && <PartyReadyCheck party={party} canControl={control} />}
      <PartyInvite party={party} isHost={hosting} />

      <PanelSection aria-labelledby={peopleId}>
        <SectionLabel id={peopleId}>{t('party.people.title')}</SectionLabel>
        <ItemList>
          {partyMembers(party).map(member => (
            <PartyMemberRow
              key={member.userId ?? member.publicId}
              party={party}
              member={member}
              me={me}
              readyCheck={readyCheck}
            />
          ))}
        </ItemList>
      </PanelSection>

      <PartyQueue party={party} isHost={hosting} canControl={control} />
      <PartyHostControls party={party} isHost={hosting} />
      <LeaveButton sessionId={party.publicId} />
    </Panel>
  )
}
