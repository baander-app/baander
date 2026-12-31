import { ConfirmDialog } from '@/shared/components/confirm-dialog'
import type { OutsideAddress } from '../../lib/outside-address'

interface OutsideLinkDialogProps {
  address: OutsideAddress
  onClose: () => void
  restoreFocus: () => void
}

/** Asks before a link leaves the book. The page that opens learns nothing of the app. */
export function OutsideLinkDialog({ address: { name, href }, onClose, restoreFocus }: OutsideLinkDialogProps) {
  const open = () => {
    window.open(href, '_blank', 'noopener,noreferrer')
    onClose()
  }

  return (
    <ConfirmDialog
      open
      title={`Open ${name} in the browser?`}
      description={href}
      confirmLabel="Open"
      onConfirm={open}
      onCancel={onClose}
      restoreFocus={restoreFocus}
    />
  )
}
