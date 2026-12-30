import { useEffect, useRef, useState, type ComponentProps, type FormEvent, type ReactNode } from 'react'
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

/** What a correction will do, in the words and pictures of the second step. */
export interface Confirmation {
  description: string
  content?: ReactNode
}

interface CorrectionDialogProps extends CorrectionProps {
  title: string
  description: ReactNode
  submitLabel: string
  /** Whether what was entered can be sent. */
  ready: boolean
  save: () => Promise<unknown>
  /** Asks once more before it saves. */
  confirmation?: Confirmation
  /** Whether another question follows in the dialog once this correction is saved. */
  staysOpen?: boolean
  cancelLabel?: string
  size?: ComponentProps<typeof DialogContent>['size']
  children?: ReactNode
}

/** Asks for one correction, closes once the server took it, and shows a refusal beside what was entered. */
export function CorrectionDialog({
  title,
  description,
  submitLabel,
  ready,
  save,
  confirmation,
  staysOpen = false,
  cancelLabel = 'Cancel',
  size,
  children,
  onClose,
  restoreFocus,
}: CorrectionDialogProps) {
  const [saving, setSaving] = useState(false)
  const [refusal, setRefusal] = useState<string | null>(null)
  const [confirming, setConfirming] = useState(false)
  const cancel = useRef<HTMLButtonElement>(null)

  // An Enter that is held down confirms nothing: the button that goes back has the focus first.
  useEffect(() => {
    if (confirming) cancel.current?.focus()
  }, [confirming])

  async function submit(event: FormEvent) {
    event.preventDefault()
    if (!ready || saving) return
    if (confirmation && !confirming) {
      setConfirming(true)
      return
    }
    setSaving(true)
    setRefusal(null)
    try {
      await save()
    } catch (error) {
      setRefusal(parseApiError(error, 'The correction could not be saved. Try again.').message)
      setSaving(false)
      return
    }
    setSaving(false)
    setConfirming(false)
    if (!staysOpen) onClose()
  }

  function goBack() {
    setConfirming(false)
    setRefusal(null)
  }

  const asked = confirming ? confirmation : undefined

  return (
    <Dialog open onOpenChange={open => { if (!open && !saving) onClose() }}>
      <DialogContent
        size={size}
        // The context panel, which renders this dialog, closes on an Escape that reaches it.
        onKeyDown={event => { if (event.key === 'Escape') event.stopPropagation() }}
        onCloseAutoFocus={event => {
          event.preventDefault()
          restoreFocus()
        }}
      >
        <DialogHeader>
          <DialogTitle>{title}</DialogTitle>
          <DialogDescription aria-live={confirmation && 'polite'}>{asked?.description ?? description}</DialogDescription>
        </DialogHeader>
        <Form onSubmit={submit} noValidate>
          {asked ? asked.content : children}
          {refusal && <Refusal role="alert">{refusal}</Refusal>}
          <DialogFooter>
            <Button ref={cancel} type="button" variant="outline" disabled={saving} onClick={asked ? goBack : onClose}>
              {asked ? 'Back' : cancelLabel}
            </Button>
            <Button type="submit" disabled={!ready || saving}>
              {saving ? 'Saving…' : confirmation && !asked ? 'Next' : submitLabel}
            </Button>
          </DialogFooter>
        </Form>
      </DialogContent>
    </Dialog>
  )
}
