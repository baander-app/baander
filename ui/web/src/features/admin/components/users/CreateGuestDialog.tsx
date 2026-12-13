import { useEffect, useId, useState, type FormEvent } from 'react'
import styled from 'styled-components'
import { useTranslation } from '@/shared/i18n'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { subscribeOwnership } from '@/shared/live/ownership'
import { parseApiError } from '@/features/auth/lib/parse-api-error'
import { useLibraries } from '@/features/library/hooks/use-libraries'
import {
  AdminCreateGuestRequestExpiry,
  type AdminCreateGuestRequestExpiry as GuestExpiry,
} from '@/shared/api-client/gen/endpoints'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/shared/components/ui/select'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/shared/components/ui/dialog'
import { useCreateGuest } from '../../hooks/use-users'
import { SetupLinkReveal } from './GuestSetupLinkDialog'
import { LibraryChecklist, LibraryChecklistPlaceholder } from './LibraryChecklist'

const GUEST_EXPIRIES = Object.values(AdminCreateGuestRequestExpiry)

const Form = styled.form`
  display: flex;
  flex-direction: column;
  gap: 1rem;
`

const FieldGroup = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
`

const Label = styled.label`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const GroupLabel = styled.span`
  ${textRole('label')}
  color: var(--color-muted-foreground);
`

const Hint = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const MutedText = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

const ErrorText = styled.p`
  ${textRole('body-sm')}
  color: var(--color-destructive);
`

const ErrorRow = styled.div`
  display: flex;
  align-items: center;
  gap: 1rem;
`

interface CreateGuestDialogProps {
  open: boolean
  onOpenChange: (open: boolean) => void
}

/** Creates a guest account, then shows its one-time setup link until the dialog closes. */
export function CreateGuestDialog({ open, onOpenChange }: CreateGuestDialogProps) {
  const { t } = useTranslation()
  const createGuest = useCreateGuest()
  const { reset } = createGuest
  useEffect(() => subscribeOwnership(() => {
    reset()
    onOpenChange(false)
  }), [reset, onOpenChange])

  const created = createGuest.data

  const close = () => {
    // Drops the answer, and with it the setup link; it is never shown again.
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
        {created ? (
          <>
            <DialogHeader>
              <DialogTitle>{t('admin.guests.link.createdTitle')}</DialogTitle>
              <ContentText textRole="body" element="p" text={created.user.name} />
              <DialogDescription>{t('admin.guests.link.send')}</DialogDescription>
            </DialogHeader>
            <SetupLinkReveal link={created} />
            <DialogFooter>
              <Button onClick={close}>{t('admin.guests.link.done')}</Button>
            </DialogFooter>
          </>
        ) : (
          <>
            <DialogHeader>
              <DialogTitle>{t('admin.guests.create.title')}</DialogTitle>
              <DialogDescription>{t('admin.guests.create.description')}</DialogDescription>
            </DialogHeader>
            <CreateGuestForm createGuest={createGuest} onCancel={close} />
          </>
        )}
      </DialogContent>
    </Dialog>
  )
}

/** Mounted with the dialog content, so every opening starts from an empty form. */
function CreateGuestForm({ createGuest, onCancel }: {
  createGuest: ReturnType<typeof useCreateGuest>
  onCancel: () => void
}) {
  const { t } = useTranslation()
  const nameId = useId()
  const librariesLabelId = useId()
  const [name, setName] = useState('')
  const [expiry, setExpiry] = useState<GuestExpiry>(AdminCreateGuestRequestExpiry.day)
  const [libraries, setLibraries] = useState<ReadonlySet<string>>(() => new Set())
  const failure = createGuest.error
    ? t('admin.guests.create.failed', { reason: parseApiError(createGuest.error, t('admin.unknownError')).message })
    : null

  const chooseExpiry = (value: string) => {
    const chosen = GUEST_EXPIRIES.find((option) => option === value)
    if (chosen) setExpiry(chosen)
  }

  const toggleLibrary = (libraryId: string) => {
    setLibraries((current) => {
      const next = new Set(current)
      if (next.has(libraryId)) next.delete(libraryId)
      else next.add(libraryId)

      return next
    })
  }

  const handleSubmit = (event: FormEvent) => {
    event.preventDefault()
    createGuest.mutate({ name: name.trim(), expiry, libraries: [...libraries] })
  }

  return (
    <Form onSubmit={handleSubmit}>
      <FieldGroup>
        <Label htmlFor={nameId}>{t('admin.guests.create.name')}</Label>
        <Input id={nameId} value={name} onChange={(event) => setName(event.target.value)} required maxLength={255} />
      </FieldGroup>
      <FieldGroup>
        <GroupLabel>{t('admin.guests.create.expiry')}</GroupLabel>
        <Select value={expiry} onValueChange={chooseExpiry}>
          <SelectTrigger aria-label={t('admin.guests.create.expiry')}>
            <SelectValue />
          </SelectTrigger>
          <SelectContent>
            {GUEST_EXPIRIES.map((option) => (
              <SelectItem key={option} value={option}>
                {t(`admin.guests.create.expiryOption.${option}`)}
              </SelectItem>
            ))}
          </SelectContent>
        </Select>
      </FieldGroup>
      <FieldGroup role="group" aria-labelledby={librariesLabelId}>
        <GroupLabel id={librariesLabelId}>{t('admin.guests.create.libraries')}</GroupLabel>
        <Hint>{t('admin.guests.create.librariesHint')}</Hint>
        <GuestLibraries selected={libraries} onToggle={toggleLibrary} />
      </FieldGroup>
      {failure && <ErrorText role="alert">{failure}</ErrorText>}
      <DialogFooter>
        <Button type="button" variant="outline" onClick={onCancel}>{t('common.cancel')}</Button>
        <Button type="submit" disabled={createGuest.isPending}>
          {createGuest.isPending ? t('admin.guests.create.pending') : t('admin.guests.create.submit')}
        </Button>
      </DialogFooter>
    </Form>
  )
}

function GuestLibraries({ selected, onToggle }: {
  selected: ReadonlySet<string>
  onToggle: (libraryId: string) => void
}) {
  const { t } = useTranslation()
  const libraries = useLibraries()

  if (libraries.isPending) {
    return <LibraryChecklistPlaceholder label={t('admin.guests.create.librariesLoading')} />
  }

  if (libraries.data === undefined) {
    return (
      <ErrorRow>
        <ErrorText role="alert">{t('admin.guests.create.librariesFailed')}</ErrorText>
        <Button type="button" variant="ghost" size="sm" onClick={() => libraries.refetch()} disabled={libraries.isFetching}>
          {t('common.retry')}
        </Button>
      </ErrorRow>
    )
  }

  if (libraries.data.length === 0) {
    return <MutedText>{t('admin.guests.create.noLibraries')}</MutedText>
  }

  return (
    <LibraryChecklist
      libraries={libraries.data.map((library) => ({ id: library.publicId, name: library.name }))}
      isChecked={(libraryId) => selected.has(libraryId)}
      onToggle={onToggle}
    />
  )
}
