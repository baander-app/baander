import { useId, useRef, useState, type FormEvent } from 'react'
import { useNavigate } from 'react-router-dom'
import styled from 'styled-components'
import { parseApiError, parseFieldViolations } from '@/features/auth/lib/parse-api-error'
import { Problem } from '@/shared/components/corrections/correction-styles'
import { Button } from '@/shared/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { Input } from '@/shared/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/shared/components/ui/select'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useBringList, useSubscribe } from '../api/hooks'
import type { Subscriptions } from '../api/types'
import { showRoute } from '../lib/podcast-routes'
import { BringList } from './BringList'

const Form = styled.form`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
`

const Field = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
`

const Label = styled.label`
  ${textRole('body-sm')}
  font-weight: 500;
`

/** The server's sentence, which says what is wrong with the address and what to do about it. */
function refusalText(error: unknown): string {
  const [violation] = parseFieldViolations(error, 'address')

  return violation ?? parseApiError(error, 'Bånder does not answer. Try again.').message
}

interface SubscribeDialogProps {
  /** At least one. */
  libraries: Subscriptions['libraries']
  onClose: () => void
  /** Puts the focus back, or onto the page of the show when that is open by then. */
  restoreFocus: () => void
}

/**
 * Asks for the address of a podcast, and leads to its show once the server has it. Takes the list of another app too,
 * which the server works through by itself.
 */
export function SubscribeDialog({ libraries, onClose, restoreFocus }: SubscribeDialogProps) {
  const navigate = useNavigate()
  const subscribe = useSubscribe(show => navigate(showRoute(show)))
  const bring = useBringList(onClose)
  const isSending = subscribe.isPending || bring.isPending
  const [address, setAddress] = useState('')
  const [chosen, setChosen] = useState<string | null>(null)
  const field = useRef<HTMLInputElement>(null)
  const id = useId()
  const library = libraries.find(({ publicId }) => publicId === chosen) ?? libraries[0]
  const refusal = subscribe.error && refusalText(subscribe.error)

  function enter(next: string) {
    setAddress(next)
    subscribe.reset()
  }

  function submit(event: FormEvent) {
    event.preventDefault()
    if (address.trim() === '' || isSending) return
    // The dialog goes with the page that it stands on.
    subscribe.mutate({ address: address.trim(), library: library.publicId }, { onError: () => field.current?.focus() })
  }

  return (
    <Dialog open onOpenChange={(open) => { if (!open && !isSending) onClose() }}>
      <DialogContent
        onCloseAutoFocus={(event) => {
          event.preventDefault()
          restoreFocus()
        }}
      >
        <DialogHeader>
          <DialogTitle>Subscribe to a podcast</DialogTitle>
          <DialogDescription aria-live="polite">
            Everybody who can open <ContentText text={library.name} textRole="body" /> will see this podcast.
          </DialogDescription>
        </DialogHeader>
        <Form onSubmit={submit} noValidate>
          <Field>
            <Label htmlFor={`${id}-address`}>Address of the podcast</Label>
            <Input
              ref={field}
              id={`${id}-address`}
              type="url"
              autoComplete="off"
              autoCapitalize="none"
              spellCheck={false}
              value={address}
              aria-invalid={refusal !== null}
              aria-describedby={refusal ? `${id}-refusal` : undefined}
              onChange={event => enter(event.target.value)}
            />
            {refusal && <Problem id={`${id}-refusal`} role="alert">{refusal}</Problem>}
          </Field>
          {libraries.length > 1 && (
            <Field>
              <Label htmlFor={`${id}-library`}>Library</Label>
              <Select value={library.publicId} onValueChange={setChosen} disabled={isSending}>
                <SelectTrigger id={`${id}-library`}><SelectValue /></SelectTrigger>
                <SelectContent>
                  {libraries.map(({ publicId, name }) => <SelectItem key={publicId} value={publicId}>{name}</SelectItem>)}
                </SelectContent>
              </Select>
            </Field>
          )}
          <BringList library={library.publicId} bring={bring} isDisabled={subscribe.isPending} />
          <DialogFooter>
            <Button type="button" variant="outline" disabled={isSending} onClick={onClose}>Cancel</Button>
            <Button type="submit" disabled={address.trim() === '' || isSending}>
              {subscribe.isPending ? 'Subscribing…' : 'Subscribe'}
            </Button>
          </DialogFooter>
        </Form>
      </DialogContent>
    </Dialog>
  )
}
