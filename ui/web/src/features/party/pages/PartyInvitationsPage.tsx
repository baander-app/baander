import { useState } from 'react'
import { useNavigate } from 'react-router-dom'
import styled from 'styled-components'
import {
  useGetPartySessionInvitations,
  type PartyPendingInvitationResource,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { partyFailureMessage } from '../refusal-messages'
import { partyRoute } from '../party-route'
import { requestPartyEntry } from '../services/party-entry'

const Page = styled.section`
  display: grid;
  align-content: start;
  gap: var(--space-lg);
  max-width: 40rem;
  padding: var(--space-lg);
`

const Title = styled.h1`
  margin: 0;
  ${textRole('title-lg')}
  color: var(--color-foreground);
`

const List = styled.ul`
  display: grid;
  gap: 2px;
  margin: 0;
  padding: 0;
  list-style: none;
`

const Row = styled.li`
  display: grid;
  gap: var(--space-xs);
  min-height: 3rem;
  padding: var(--space-sm);
  border-radius: var(--radius-md);
`

const RowLine = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-md);
  min-width: 0;
`

const RowText = styled.div`
  display: grid;
  flex: 1;
  min-width: 0;
`

const Kind = styled.span`
  ${textRole('body')}
  color: var(--color-foreground);
`

const Host = styled(ContentText)`
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
  color: var(--color-muted-foreground);
`

const Muted = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const ErrorText = styled.p`
  margin: 0;
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

const LoadingRows = styled.div`
  display: grid;
  gap: 2px;
`

const RowSkeleton = styled(Skeleton)`
  height: 3rem;
  border-radius: var(--radius-md);
`

function InvitationRow({ invitation, onJoin, onFailed }: {
  invitation: PartyPendingInvitationResource
  onJoin: () => void
  onFailed: (error: unknown) => void
}) {
  const { t } = useTranslation()
  const interfaceLanguage = useInterfaceLanguage()
  const navigate = useNavigate()
  const [pending, setPending] = useState(false)

  // The tap on Join is the gesture the browser needs to start the party's playback here.
  const join = () => {
    setPending(true)
    onJoin()
    requestPartyEntry({
      entry: {
        action: 'join',
        partyId: invitation.partyId,
      },
      onEntered: partyId => navigate(partyRoute(partyId)),
      onFailed,
    }).finally(() => {
      setPending(false)
    })
  }

  return (
    <Row>
      <RowLine>
        <RowText>
          <Kind>{t(`party.kind.${invitation.kind}`)}</Kind>
          {invitation.hostDisplayName === null
            ? <Host element="span" textRole="body-sm" language={interfaceLanguage} text={t('party.entry.invitations.noHost')} />
            : (
                <Host
                  element="span"
                  textRole="body-sm"
                  language={interfaceLanguage}
                  text={t('party.entry.invitations.hostedBy', { name: invitation.hostDisplayName })}
                />
              )}
        </RowText>
        <Button size="sm" disabled={pending} onClick={join}>
          {pending ? t('party.entry.joining') : t('party.entry.join')}
        </Button>
      </RowLine>
    </Row>
  )
}

/**
 * The parties the user is invited to and has not joined, each with Join. A join the party refuses
 * says why, and the list is read again, since the refusal may mean the invitation is gone.
 */
export function PartyInvitationsPage() {
  const { t } = useTranslation()
  const [failure, setFailure] = useState<string | null>(null)
  const invitations = useGetPartySessionInvitations({
    query: {
      retry: false,
    },
  })
  const rows = invitations.data?.data ?? []

  const reread = () => {
    invitations.refetch().catch(() => undefined)
  }

  const joinFailed = (error: unknown) => {
    setFailure(partyFailureMessage(error, t))
    reread()
  }

  return (
    <Page>
      <Title>{t('party.entry.invitations.title')}</Title>

      {failure !== null && <ErrorText role="alert">{failure}</ErrorText>}

      {invitations.isPending && (
        <LoadingRows role="status" aria-busy="true" aria-label={t('party.entry.invitations.loading')}>
          <RowSkeleton />
          <RowSkeleton />
        </LoadingRows>
      )}

      {invitations.isError && (
        <div role="alert">
          <ErrorText>{t('party.entry.invitations.failed')}</ErrorText>
          <Button variant="ghost" onClick={reread}>{t('party.entry.retry')}</Button>
        </div>
      )}

      {invitations.isSuccess && rows.length === 0 && <Muted>{t('party.entry.invitations.empty')}</Muted>}

      {rows.length > 0 && (
        <List>
          {rows.map(invitation => (
            <InvitationRow
              key={invitation.partyId}
              invitation={invitation}
              onJoin={() => setFailure(null)}
              onFailed={joinFailed}
            />
          ))}
        </List>
      )}
    </Page>
  )
}
