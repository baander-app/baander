import { useId } from 'react'
import type { PartyInvitationResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { useTranslation } from '@/shared/i18n'
import { useInvitationChange } from '../hooks/use-invitation-change'
import { withdrawInvitation } from '../services/party-actions'
import {
  ErrorText,
  ItemList,
  ItemName,
  ItemRow,
  ItemText,
  Muted,
  SectionLabel,
} from './party-styles'

interface PartyInvitedPeopleProps {
  sessionId: string
  /** The invitations whose people are not in the party. */
  invitations: PartyInvitationResource[]
}

/**
 * The people the host waits for, with those who declined marked, each with Withdraw; nothing while
 * there are none. The failure of a withdrawal stands under the list, since the row it belongs to
 * is gone when the person has just joined.
 */
export function PartyInvitedPeople({ sessionId, invitations }: PartyInvitedPeopleProps) {
  const { t } = useTranslation()
  const labelId = useId()
  const { pending, failure, run } = useInvitationChange(sessionId)

  return (
    <>
      {invitations.length > 0 && (
        <>
          <SectionLabel id={labelId}>{t('party.invite.sent')}</SectionLabel>
          <ItemList aria-labelledby={labelId}>
            {invitations.map(({ userId, displayName, declinedAt }) => (
              <ItemRow key={userId}>
                <ItemText>
                  <ItemName element="span" textRole="body-sm" text={displayName} />
                </ItemText>
                {declinedAt !== null && <Muted>{t('party.invite.declined')}</Muted>}
                <Button
                  size="xs"
                  variant="ghost"
                  aria-label={t('party.invite.withdrawLabel', { name: displayName })}
                  disabled={pending}
                  onClick={() => run(() => withdrawInvitation(sessionId, userId), t('party.invite.withdrawFailed'))}
                >
                  {t('party.invite.withdraw')}
                </Button>
              </ItemRow>
            ))}
          </ItemList>
        </>
      )}
      {failure !== null && <ErrorText role="alert">{failure}</ErrorText>}
    </>
  )
}
