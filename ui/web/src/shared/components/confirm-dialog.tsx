import styled from 'styled-components'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { Button } from '@/shared/components/ui/button'

interface ConfirmDialogProps {
  open: boolean
  onConfirm: () => void
  onCancel: () => void
  title: string
  /** What the answer brings about, where the question does not say it. */
  description?: string
  confirmLabel?: string
  cancelLabel?: string
  variant?: 'destructive' | 'default'
  /** Takes the focus as the dialog closes, for one that no trigger of its own opened. */
  restoreFocus?: () => void
}

const StyledDialogContent = styled(DialogContent)`
  @media (min-width: 640px) {
    max-width: 28rem;
  }
`

export function ConfirmDialog({
  open,
  onConfirm,
  onCancel,
  title,
  description,
  confirmLabel = 'Confirm',
  cancelLabel = 'Cancel',
  variant = 'default',
  restoreFocus,
}: ConfirmDialogProps) {
  const content = {
    ...(description === undefined && { 'aria-describedby': undefined }),
    ...(restoreFocus && {
      onCloseAutoFocus: (event: Event) => {
        event.preventDefault()
        restoreFocus()
      },
    }),
  }

  return (
    <Dialog open={open} onOpenChange={(v) => { if (!v) onCancel() }}>
      <StyledDialogContent {...content}>
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          {description !== undefined && <DialogDescription>{description}</DialogDescription>}
        </DialogHeader>
        <DialogFooter>
          <Button variant="outline" onClick={onCancel}>
            {cancelLabel}
          </Button>
          <Button
            variant={variant === 'destructive' ? 'destructive' : 'default'}
            onClick={onConfirm}
          >
            {confirmLabel}
          </Button>
        </DialogFooter>
      </StyledDialogContent>
    </Dialog>
  )
}
