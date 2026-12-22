import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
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
import styled from 'styled-components'
import type { AdminDownloadResource } from '@/shared/api-client/gen/endpoints'
import { useDiscardDownload } from '../../hooks/use-admin-downloads'

const ErrorText = styled.p`
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

interface DiscardDownloadDialogProps {
  download: AdminDownloadResource | null
  onDone: () => void
}

/** Confirms discarding a download before the request is sent, and keeps the dialog open with the reason if it fails. */
export function DiscardDownloadDialog({ download, onDone }: DiscardDownloadDialogProps) {
  return (
    <Dialog
      open={download !== null}
      onOpenChange={(open) => {
        if (!open) onDone()
      }}
    >
      <DialogContent>
        {download && <DiscardConfirmation key={download.id} download={download} onDone={onDone} />}
      </DialogContent>
    </Dialog>
  )
}

function DiscardConfirmation({ download, onDone }: { download: AdminDownloadResource; onDone: () => void }) {
  const { t } = useTranslation()
  const discard = useDiscardDownload()
  const title = download.title ?? download.id
  const failure = discard.error
    ? t('admin.media.downloads.discardFailed', { reason: parseApiError(discard.error, t('admin.unknownError')).message })
    : null

  const confirm = () => {
    discard.mutate(download.id, guardMutationCallbacks({ onSuccess: onDone }))
  }

  return (
    <>
      <DialogHeader>
        <DialogTitle>{t('admin.media.downloads.discardTitle')}</DialogTitle>
        <DialogDescription>
          {t('admin.media.downloads.discardDescription', { title })}
        </DialogDescription>
      </DialogHeader>
      {failure && <ErrorText role="alert">{failure}</ErrorText>}
      <DialogFooter>
        <Button variant="outline" onClick={onDone}>{t('common.cancel')}</Button>
        <Button variant="destructive" onClick={confirm} disabled={discard.isPending}>
          {discard.isPending ? t('admin.media.downloads.discarding') : t('admin.media.downloads.discardConfirm')}
        </Button>
      </DialogFooter>
    </>
  )
}
