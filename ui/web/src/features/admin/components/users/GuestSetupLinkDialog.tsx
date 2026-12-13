import { useEffect, useState } from 'react'
import styled from 'styled-components'
import { Copy } from 'lucide-react'
import { useInterfaceLanguage, useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { subscribeOwnership } from '@/shared/live/ownership'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import type { GuestSetupLinkResource } from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import type { AdminUser } from '../../api/user-admin-api'
import { useIssueGuestSetupLink } from '../../hooks/use-users'
import { formatDateTime } from './format-date-time'

type CopyState = 'idle' | 'copied' | 'failed'

const Stack = styled.div`
  display: flex;
  flex-direction: column;
  gap: 1rem;
`

const LinkRow = styled.div`
  display: flex;
  align-items: center;
  gap: 0.5rem;
`

const LinkField = styled(Input)`
  flex: 1;
  min-width: 0;
`

const Note = styled.p`
  ${textRole('body-sm')}
`

const CopyStatus = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const ErrorText = styled.p`
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

/**
 * Shows a guest's setup link, which the server returns once, with a copy action and when it
 * stops working. Closing the dialog that holds it discards the link.
 */
export function SetupLinkReveal({ link }: { link: GuestSetupLinkResource }) {
  const { t } = useTranslation()
  const language = useInterfaceLanguage()
  const [copyState, setCopyState] = useState<CopyState>('idle')

  const copy = async () => {
    try {
      await navigator.clipboard.writeText(link.setupUrl)
      setCopyState('copied')
    } catch {
      setCopyState('failed')
    }
  }

  return (
    <Stack>
      <LinkRow>
        <LinkField
          readOnly
          value={link.setupUrl}
          aria-label={t('admin.guests.link.label')}
          onFocus={(event) => event.currentTarget.select()}
        />
        <Button size="sm" variant="outline" onClick={copy}>
          <Copy size={14} /> {t('admin.guests.link.copy')}
        </Button>
      </LinkRow>
      <Note>{t('admin.guests.link.note', { time: formatDateTime(link.setupLinkExpiresAt, language) })}</Note>
      <CopyStatus aria-live="polite">
        {copyState === 'copied' && t('admin.guests.link.copied')}
        {copyState === 'failed' && t('admin.guests.link.copyFailed')}
      </CopyStatus>
    </Stack>
  )
}

interface GuestSetupLinkDialogProps {
  user: AdminUser | null
  open: boolean
  onOpenChange: (open: boolean) => void
}

/** Issues a guest a new setup link after confirmation, then shows the link once. */
export function GuestSetupLinkDialog({ user, open, onOpenChange }: GuestSetupLinkDialogProps) {
  const { t } = useTranslation()
  const issue = useIssueGuestSetupLink()
  const { reset } = issue
  useEffect(() => subscribeOwnership(() => {
    reset()
    onOpenChange(false)
  }), [reset, onOpenChange])

  if (!user) return null

  const issued = issue.data
  const failure = issue.error
    ? t('admin.guests.link.issueFailed', { reason: parseApiError(issue.error, t('admin.unknownError')).message })
    : null

  const close = () => {
    // Drops the answer, and with it the link; it is never shown again.
    reset()
    onOpenChange(false)
  }

  const handleOpenChange = (next: boolean) => {
    if (next) {
      onOpenChange(true)
      return
    }

    close()
  }

  return (
    <Dialog open={open} onOpenChange={handleOpenChange}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>{t('admin.guests.link.newTitle')}</DialogTitle>
          <ContentText textRole="body" element="p" text={user.name} />
          <DialogDescription>
            {issued ? t('admin.guests.link.send') : t('admin.guests.link.newDescription')}
          </DialogDescription>
        </DialogHeader>
        {issued ? (
          <SetupLinkReveal link={issued} />
        ) : (
          failure && <ErrorText role="alert">{failure}</ErrorText>
        )}
        <DialogFooter>
          {issued ? (
            <Button onClick={close}>{t('admin.guests.link.done')}</Button>
          ) : (
            <>
              <Button variant="outline" onClick={close}>{t('common.cancel')}</Button>
              <Button variant="destructive" onClick={() => issue.mutate(user.publicId)} disabled={issue.isPending}>
                {issue.isPending ? t('admin.guests.link.issuing') : t('admin.guests.link.issue')}
              </Button>
            </>
          )}
        </DialogFooter>
      </DialogContent>
    </Dialog>
  )
}
