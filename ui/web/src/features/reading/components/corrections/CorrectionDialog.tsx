import { useState, type FormEvent, type ReactNode } from 'react'
import styled from 'styled-components'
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
import { textRole } from '@/shared/theme'

const Form = styled.form`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
`

const Refusal = styled.p`
  ${textRole('body-sm')}
  margin: 0;
  color: var(--color-destructive);
`

/** What every correction gets from the page that opens it. */
export interface CorrectionProps {
  onClose: () => void
  /** Puts the focus back; the control that opened the dialog can be gone after the correction. */
  restoreFocus: () => void
}

interface CorrectionDialogProps extends CorrectionProps {
  title: string
  description: ReactNode
  submitLabel: string
  /** Whether what was entered can be sent. */
  ready: boolean
  save: () => Promise<unknown>
  children?: ReactNode
}

/** Asks for one correction, closes once the server took it, and shows a refusal beside what was entered. */
export function CorrectionDialog({
  title,
  description,
  submitLabel,
  ready,
  save,
  children,
  onClose,
  restoreFocus,
}: CorrectionDialogProps) {
  const [saving, setSaving] = useState(false)
  const [refusal, setRefusal] = useState<string | null>(null)

  async function submit(event: FormEvent) {
    event.preventDefault()
    if (!ready || saving) return
    setSaving(true)
    setRefusal(null)
    try {
      await save()
      onClose()
    } catch (error) {
      setRefusal(parseApiError(error, 'The correction could not be saved. Try again.').message)
      setSaving(false)
    }
  }

  return (
    <Dialog open onOpenChange={open => { if (!open && !saving) onClose() }}>
      <DialogContent
        // The context panel, which renders this dialog, closes on an Escape that reaches it.
        onKeyDown={event => { if (event.key === 'Escape') event.stopPropagation() }}
        onCloseAutoFocus={event => {
          event.preventDefault()
          restoreFocus()
        }}
      >
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription>{description}</DialogDescription>
        </DialogHeader>
        <Form onSubmit={submit} noValidate>
          {children}
          {refusal && <Refusal role="alert">{refusal}</Refusal>}
          <DialogFooter>
            <Button type="button" variant="outline" disabled={saving} onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={!ready || saving}>{saving ? 'Saving…' : submitLabel}</Button>
          </DialogFooter>
        </Form>
      </DialogContent>
    </Dialog>
  )
}
