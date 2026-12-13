import { useId, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import {
  getGetPartyJoinRequestIndexQueryKey,
  type PartyJoinRequestResource,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { useTranslation } from '@/shared/i18n'
import { usePartyJoinRequests } from '../hooks/use-party-join-requests'
import { admitJoinRequest, declineJoinRequest } from '../services/party-actions'
import {
  Actions,
  ErrorText,
  ItemList,
  ItemName,
  ItemRow,
  ItemText,
  PanelSection,
  SectionLabel,
} from './party-styles'

interface PartyJoinRequestsProps {
  sessionId: string
}

function JoinRequestRow({ sessionId, request }: PartyJoinRequestsProps & { request: PartyJoinRequestResource }) {
  const { t } = useTranslation()
  const queryClient = useQueryClient()
  const [pending, setPending] = useState(false)
  const [failed, setFailed] = useState(false)

  const answer = async (send: (sessionId: string, userId: string) => Promise<void>) => {
    setPending(true)
    setFailed(false)
    try {
      await send(sessionId, request.userId)
    } catch {
      setFailed(true)
    } finally {
      setPending(false)
      await queryClient.invalidateQueries({ queryKey: getGetPartyJoinRequestIndexQueryKey(sessionId) })
    }
  }

  return (
    <ItemRow>
      <ItemText>
        <ItemName element="span" textRole="body-sm" text={request.displayName} />
        {failed && <ErrorText role="alert">{t('party.actionFailed')}</ErrorText>}
      </ItemText>
      <Actions>
        <Button size="xs" disabled={pending} onClick={() => answer(admitJoinRequest)}>
          {t('party.requests.admit')}
        </Button>
        <Button size="xs" variant="ghost" disabled={pending} onClick={() => answer(declineJoinRequest)}>
          {t('party.requests.decline')}
        </Button>
      </Actions>
    </ItemRow>
  )
}

/** The host's pending requests to join, each with Admit and Decline; nothing while there are none. */
export function PartyJoinRequests({ sessionId }: PartyJoinRequestsProps) {
  const { t } = useTranslation()
  const labelId = useId()
  const requests = usePartyJoinRequests()
  if (requests.length === 0) {
    return null
  }

  return (
    <PanelSection aria-labelledby={labelId}>
      <SectionLabel id={labelId}>{t('party.requests.title')}</SectionLabel>
      <ItemList>
        {requests.map(request => (
          <JoinRequestRow key={request.userId} sessionId={sessionId} request={request} />
        ))}
      </ItemList>
    </PanelSection>
  )
}
