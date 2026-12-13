import { useState } from 'react'
import styled from 'styled-components'
import { MoreHorizontal, UserMinus } from 'lucide-react'
import type { PartyMemberResource, PartySessionResource } from '@/shared/api-client/gen/endpoints'
import { apiErrorReason } from '@/features/auth/lib/parse-api-error'
import { ConfirmDialog } from '@/shared/components/confirm-dialog'
import { Badge } from '@/shared/components/ui/badge'
import { Button } from '@/shared/components/ui/button'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuTrigger,
} from '@/shared/components/ui/dropdown-menu'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { memberRowState } from '../party-state'
import { removeMember, returnToParty, transferHost } from '../services/party-actions'
import { ErrorText, ItemLine, ItemName, ItemRow, ItemText } from './party-styles'

const StateLabel = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

type Confirmation = 'host' | 'remove'

interface PartyMemberRowProps {
  party: PartySessionResource
  member: PartyMemberResource
  /** The signed-in user's public ID. */
  me: string | null
  /** During the ready check a following member's row says whether their player has loaded. */
  readyCheck: boolean
}

/** What a member's row says about them: loaded or not in the ready check, their sync state otherwise. */
function useStateLabel(member: PartyMemberResource, readyCheck: boolean): string | null {
  const { t } = useTranslation()
  if (readyCheck && member.state === 'following') {
    return member.loaded === true ? t('party.memberState.ready') : t('party.memberState.loading')
  }
  const state = memberRowState(member)
  return state === null ? null : t(`party.memberState.${state}`)
}

export function PartyMemberRow({ party, member, me, readyCheck }: PartyMemberRowProps) {
  const { t } = useTranslation()
  const [confirming, setConfirming] = useState<Confirmation | null>(null)
  const [pending, setPending] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const stateLabel = useStateLabel(member, readyCheck)
  const name = member.displayName ?? ''
  const userId = member.userId ?? null
  const self = userId !== null && userId === me
  const viewerHosts = me !== null && party.hostUserId === me

  const run = async (action: () => Promise<void>, failure: (reason: string | null) => string) => {
    setConfirming(null)
    setPending(true)
    setError(null)
    try {
      await action()
    } catch (cause) {
      setError(failure(apiErrorReason(cause)))
    } finally {
      setPending(false)
    }
  }

  const handOver = () => run(
    () => transferHost(party.publicId, userId ?? ''),
    reason => reason === 'party_may_not_host'
      ? t('party.people.mayNotHost', { name })
      : t('party.actionFailed'),
  )

  const remove = () => run(
    () => removeMember(party.publicId, userId ?? ''),
    () => t('party.actionFailed'),
  )

  const backToParty = () => run(
    () => returnToParty(party.publicId),
    () => t('party.actionFailed'),
  )

  return (
    <ItemRow>
      <ItemText>
        <ItemLine>
          <ItemName element="span" textRole="body-sm" text={name} />
          {member.role === 'host' && <Badge variant="secondary">{t('party.host')}</Badge>}
          {self && <Badge variant="outline">{t('party.you')}</Badge>}
        </ItemLine>
        {stateLabel !== null && <StateLabel>{stateLabel}</StateLabel>}
        {error !== null && <ErrorText role="alert">{error}</ErrorText>}
      </ItemText>

      {self && member.state === 'stepped_out' && (
        <Button size="xs" variant="outline" disabled={pending} onClick={backToParty}>
          {t('party.people.backToParty')}
        </Button>
      )}

      {viewerHosts && !self && userId !== null && (
        <DropdownMenu>
          <DropdownMenuTrigger asChild>
            <Button
              variant="ghost"
              size="icon-xs"
              disabled={pending}
              aria-label={t('party.people.actions', { name })}
            >
              <MoreHorizontal />
            </Button>
          </DropdownMenuTrigger>
          <DropdownMenuContent align="end">
            {/* The server refuses an away member as host: the role would pass straight back. */}
            <DropdownMenuItem disabled={member.state === 'away'} onSelect={() => setConfirming('host')}>
              {t('party.people.makeHost')}
            </DropdownMenuItem>
            <DropdownMenuItem variant="destructive" onSelect={() => setConfirming('remove')}>
              <UserMinus />
              {t('party.people.remove')}
            </DropdownMenuItem>
          </DropdownMenuContent>
        </DropdownMenu>
      )}

      <ConfirmDialog
        open={confirming === 'host'}
        title={t('party.confirm.makeHostTitle', { name })}
        description={t('party.confirm.makeHostBody', { name })}
        confirmLabel={t('party.people.makeHost')}
        cancelLabel={t('party.confirm.cancel')}
        onConfirm={handOver}
        onCancel={() => setConfirming(null)}
      />
      <ConfirmDialog
        open={confirming === 'remove'}
        variant="destructive"
        title={t('party.confirm.removeTitle', { name })}
        description={t('party.confirm.removeBody', { name })}
        confirmLabel={t('party.confirm.removeConfirm')}
        cancelLabel={t('party.confirm.cancel')}
        onConfirm={remove}
        onCancel={() => setConfirming(null)}
      />
    </ItemRow>
  )
}
