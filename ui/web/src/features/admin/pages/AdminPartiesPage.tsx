import { useState } from 'react'
import styled from 'styled-components'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { AdminPageHeader } from '../components/layout/AdminPageHeader'
import { PartyActionDialog, type PartyAction } from '../components/parties/PartyActionDialog'
import { PartyOverviewCard } from '../components/parties/PartyOverviewCard'
import { PartyRoomsSection } from '../components/parties/PartyRoomsSection'
import { useAdminParties } from '../hooks/use-admin-parties'

const Container = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1.5rem;
  padding: 1.5rem;
`

const PartyStack = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
`

const CardPlaceholder = styled(Skeleton)`
  height: 12rem;
  border-radius: var(--radius-lg);
  background-color: var(--color-muted);
`

const ErrorBlock = styled.div`
  display: flex;
  flex-direction: column;
  align-items: flex-start;
  gap: 1rem;
`

const ErrorText = styled.p`
  ${textRole('body')}
  color: var(--color-destructive);
`

const EmptyText = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

interface ActionDialogState {
  action: PartyAction
  open: boolean
}

/**
 * Super admins see every running party here without joining it, and end it or remove a member.
 * Below the parties they see every party room, and delete one.
 */
export function AdminPartiesPage() {
  const { t } = useTranslation()
  const parties = useAdminParties()
  const [dialog, setDialog] = useState<ActionDialogState | null>(null)

  const confirm = (action: PartyAction) => {
    setDialog({ action, open: true })
  }

  const handleDialogOpenChange = (open: boolean) => {
    setDialog((current) => current && { ...current, open })
  }

  return (
    <Container>
      <AdminPageHeader title={t('admin.parties.title')} subtitle={t('admin.parties.subtitle')} />

      {parties.isPending ? (
        <PartyStack aria-busy="true" aria-label={t('admin.parties.loading')}>
          <CardPlaceholder />
          <CardPlaceholder />
        </PartyStack>
      ) : parties.data === undefined ? (
        <ErrorBlock>
          <ErrorText role="alert">{t('admin.parties.loadFailed')}</ErrorText>
          <Button variant="ghost" onClick={() => parties.refetch()} disabled={parties.isFetching}>
            {t('common.retry')}
          </Button>
        </ErrorBlock>
      ) : parties.data.length === 0 ? (
        <EmptyText>{t('admin.parties.empty')}</EmptyText>
      ) : (
        <PartyStack>
          {parties.data.map((party) => (
            <PartyOverviewCard
              key={party.publicId}
              party={party}
              onEnd={() => confirm({ kind: 'end', party })}
              onRemove={(member) => confirm({ kind: 'remove', party, member })}
            />
          ))}
        </PartyStack>
      )}

      <PartyRoomsSection />

      <PartyActionDialog
        action={dialog?.action ?? null}
        open={dialog?.open ?? false}
        onOpenChange={handleDialogOpenChange}
      />
    </Container>
  )
}
