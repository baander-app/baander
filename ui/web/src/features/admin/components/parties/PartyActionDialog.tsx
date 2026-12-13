import styled from 'styled-components'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { guardMutationCallbacks } from '@/shared/live/ownership'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { Button } from '@/shared/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import type {
  PartyOverviewResource,
  PartyOverviewResourceMembersItem,
} from '@/shared/api-client/gen/endpoints'
import { useEndParty, useRemovePartyMember } from '../../hooks/use-admin-parties'

export type PartyAction =
  | { kind: 'end'; party: PartyOverviewResource }
  | { kind: 'remove'; party: PartyOverviewResource; member: PartyOverviewResourceMembersItem }

const ErrorText = styled.p`
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

interface PartyActionDialogProps {
  /** The action to confirm; it stays set while the dialog closes, so the content does not empty during the fade. */
  action: PartyAction | null
  open: boolean
  onOpenChange: (open: boolean) => void
}

/** Asks a super admin to confirm ending a party or removing a member before the request is sent. */
export function PartyActionDialog({ action, open, onOpenChange }: PartyActionDialogProps) {
  const close = () => onOpenChange(false)

  return (
    <Dialog open={open} onOpenChange={onOpenChange}>
      <DialogContent>
        {action?.kind === 'end' && (
          <EndPartyConfirmation key={action.party.publicId} party={action.party} onDone={close} />
        )}
        {action?.kind === 'remove' && (
          <RemoveMemberConfirmation
            key={`${action.party.publicId}:${action.member.userId}`}
            party={action.party}
            member={action.member}
            onDone={close}
          />
        )}
      </DialogContent>
    </Dialog>
  )
}

function EndPartyConfirmation({ party, onDone }: { party: PartyOverviewResource; onDone: () => void }) {
  const { t } = useTranslation()
  const endParty = useEndParty()
  const failure = endParty.error
    ? t('admin.parties.end.failed', { reason: parseApiError(endParty.error, t('admin.unknownError')).message })
    : null

  const confirm = () => {
    endParty.mutate(party.publicId, guardMutationCallbacks({ onSuccess: onDone }))
  }

  return (
    <>
      <DialogHeader>
        <DialogTitle>{t('admin.parties.end.title')}</DialogTitle>
        <DialogDescription>{t('admin.parties.end.description')}</DialogDescription>
      </DialogHeader>
      {failure && <ErrorText role="alert">{failure}</ErrorText>}
      <DialogFooter>
        <Button variant="outline" onClick={onDone}>{t('common.cancel')}</Button>
        <Button variant="destructive" onClick={confirm} disabled={endParty.isPending}>
          {endParty.isPending ? t('admin.parties.end.pending') : t('admin.parties.end.confirm')}
        </Button>
      </DialogFooter>
    </>
  )
}

function RemoveMemberConfirmation({ party, member, onDone }: {
  party: PartyOverviewResource
  member: PartyOverviewResourceMembersItem
  onDone: () => void
}) {
  const { t } = useTranslation()
  const removeMember = useRemovePartyMember()
  const failure = removeMember.error
    ? t('admin.parties.remove.failed', { reason: parseApiError(removeMember.error, t('admin.unknownError')).message })
    : null

  const confirm = () => {
    removeMember.mutate(
      { partyId: party.publicId, userId: member.userId },
      guardMutationCallbacks({ onSuccess: onDone }),
    )
  }

  return (
    <>
      <DialogHeader>
        <DialogTitle>{t('admin.parties.remove.title')}</DialogTitle>
        <ContentText textRole="body" element="p" text={member.name} />
        <DialogDescription>{t('admin.parties.remove.description')}</DialogDescription>
      </DialogHeader>
      {failure && <ErrorText role="alert">{failure}</ErrorText>}
      <DialogFooter>
        <Button variant="outline" onClick={onDone}>{t('common.cancel')}</Button>
        <Button variant="destructive" onClick={confirm} disabled={removeMember.isPending}>
          {removeMember.isPending ? t('admin.parties.remove.pending') : t('admin.parties.remove.confirm')}
        </Button>
      </DialogFooter>
    </>
  )
}
