import { useEffect, useId, useRef, useState, type FormEvent } from 'react'
import styled, { css } from 'styled-components'
import {
  Dialog,
  DialogContent,
  DialogHeader,
  DialogTitle,
  DialogDescription,
} from '@/shared/components/ui/dialog'
import { Button } from '@/shared/components/ui/button'
import { Input } from '@/shared/components/ui/input'
import { Select, SelectTrigger, SelectValue, SelectContent, SelectItem } from '@/shared/components/ui/select'
import { LIBRARY_TYPE_LABELS, LIBRARY_TYPES, type CreateLibraryPayload, type Library } from '../api/library-api'
import { useDraft } from '@/shared/drafts/use-draft'
import { captureOwnership, isCurrentOwnership, subscribeOwnership } from '@/shared/live/ownership'
import { usePathValidation } from '../hooks/use-path-validation'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'

const DialogBody = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const Form = styled.form`
  margin-top: 1rem;
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
`

const FieldGroup = styled.div`
  display: flex;
  flex-direction: column;
`

const Label = styled.label`
  margin-bottom: 0.25rem;
  display: block;
  ${textRole('body')}
  font-weight: 500;
`

const InputWrapper = styled.div`
  position: relative;
`

const ValidatingHint = styled.span`
  position: absolute;
  right: 0.5rem;
  top: 50%;
  transform: translateY(-50%);
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const PathHint = styled.p<{ $valid: boolean }>`
  margin-top: 0.25rem;
  ${textRole('caption')}
  ${(p) => p.$valid
    ? css`color: var(--color-success);`
    : css`color: var(--color-destructive);`
  }
`

const Actions = styled.div`
  display: flex;
  justify-content: flex-end;
  gap: 0.5rem;
  padding-top: 0.5rem;
`

const Conflict = styled.div`
  display: flex;
  flex-wrap: wrap;
  gap: 0.5rem;

  p {
    flex-basis: 100%;
  }
`

const InfoBox = styled.div`
  border-radius: var(--radius-md);
  background-color: var(--color-secondary);
  padding: 0.75rem;
  ${textRole('caption')}
  color: var(--color-muted-foreground);

  p {
    margin: 0.125rem 0;
  }

  .capitalize {
    text-transform: capitalize;
  }
`

const MonoValue = styled.span`
  ${textRole('mono-sm')}
`

const NameInDescription = styled(ContentText)`
  font-weight: 500;
`

const CheckboxLabel = styled.label`
  margin-top: 1rem;
  display: flex;
  align-items: flex-start;
  gap: 0.75rem;
  cursor: pointer;
  border-radius: var(--radius-md);
  border: 1px solid var(--color-border);
  background-color: color-mix(in srgb, var(--color-secondary) 50%, transparent);
  padding: 0.75rem;
  transition: background-color 0.15s;

  &:hover {
    background-color: var(--color-secondary);
  }

  input[type="checkbox"] {
    margin-top: 0.125rem;
    height: 1rem;
    width: 1rem;
    flex-shrink: 0;
    border-radius: var(--radius-sm);
    accent-color: var(--color-accent-text);
  }

  p:first-of-type {
    ${textRole('body')}
    font-weight: 500;
  }

  p:last-of-type {
    margin-top: 0.125rem;
    ${textRole('caption')}
    color: var(--color-muted-foreground);
  }
`

const Choice = styled.fieldset`
  min-width: 0;
  margin: 0;
  border: none;
  padding: 0;

  legend {
    margin-bottom: 0.25rem;
    padding: 0;
    ${textRole('body')}
    font-weight: 500;
  }

  label {
    display: flex;
    align-items: baseline;
    gap: 0.5rem;
    padding-block: 0.25rem;
    ${textRole('body')}
    cursor: pointer;
  }

  input {
    flex-shrink: 0;
    margin: 0;
    accent-color: var(--color-accent-text);
  }
`

interface CreateLibraryDialogProps {
  open: boolean
  onClose: () => void
  onSubmit: (data: CreateLibraryPayload) => void
  isPending: boolean
}

export function CreateLibraryDialog(props: CreateLibraryDialogProps) {
  if (!props.open) return null

  return <CreateLibraryForm {...props} />
}

function CreateLibraryForm({ open, onClose, onSubmit, isPending }: CreateLibraryDialogProps) {
  const [name, setName] = useState('')
  const [path, setPath] = useState('')
  const [type, setType] = useState('music')
  const [followsFeeds, setFollowsFeeds] = useState(false)
  const [slug, setSlug] = useState('')
  const { result: pathResult, isValidating, validate } = usePathValidation()
  const id = useId()
  const isPodcast = type === 'podcast'
  const isKept = isPodcast && followsFeeds
  const isPathMissing = !isKept && (!path || (pathResult !== null && !pathResult.valid))

  const handleSubmit = (e: FormEvent) => {
    e.preventDefault()
    onSubmit({ name, type, ...(isKept ? { kept: true } : { path }), slug: slug || undefined })
  }

  return (
    <Dialog open={open} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Add Library</DialogTitle>
          <DialogDescription>
            {isKept
              ? 'Create a library for the podcasts that people subscribe to. Bånder keeps the episodes in its own storage.'
              : 'Create a new media library by pointing to a filesystem path.'}
          </DialogDescription>
        </DialogHeader>

        <Form onSubmit={handleSubmit}>
          <FieldGroup>
            <Label htmlFor={`${id}-name`}>Name</Label>
            <Input
              id={`${id}-name`}
              value={name}
              onChange={(e) => setName(e.target.value)}
              placeholder="My Music"
              required
            />
          </FieldGroup>

          <FieldGroup>
            <Label htmlFor={`${id}-type`}>Type</Label>
            <Select value={type} onValueChange={setType}>
              <SelectTrigger id={`${id}-type`}>
                <SelectValue />
              </SelectTrigger>
              <SelectContent>
                {LIBRARY_TYPES.map((t) => (
                  <SelectItem key={t} value={t}>
                    {LIBRARY_TYPE_LABELS[t]}
                  </SelectItem>
                ))}
              </SelectContent>
            </Select>
          </FieldGroup>

          {isPodcast && (
            <Choice>
              <legend>Episodes</legend>
              <label>
                <input type="radio" name={`${id}-source`} checked={!followsFeeds} onChange={() => setFollowsFeeds(false)} />
                From a folder on the server
              </label>
              <label>
                <input type="radio" name={`${id}-source`} checked={followsFeeds} onChange={() => setFollowsFeeds(true)} />
                Bånder gets them from their feeds
              </label>
            </Choice>
          )}

          {!isKept && (
            <FieldGroup>
              <Label htmlFor={`${id}-path`}>Path</Label>
              <InputWrapper>
                <Input
                  id={`${id}-path`}
                  value={path}
                  onChange={(e) => {
                    setPath(e.target.value)
                    validate(e.target.value)
                  }}
                  placeholder="/mnt/media/music"
                  required
                  style={pathResult ? (pathResult.valid ? { borderColor: 'var(--color-success)' } : { borderColor: 'var(--color-destructive)' }) : {}}
                />
                {isValidating && (
                  <ValidatingHint>Checking...</ValidatingHint>
                )}
              </InputWrapper>
              {pathResult && !isValidating && (
                <PathHint $valid={pathResult.valid}>
                  {pathResult.valid
                    ? <>Resolved: <ContentText textRole="mono-sm" text={pathResult.resolvedPath ?? ''} /></>
                    : pathResult.error}
                </PathHint>
              )}
            </FieldGroup>
          )}

          <FieldGroup>
            <Label htmlFor={`${id}-slug`}>Slug (optional)</Label>
            <Input
              id={`${id}-slug`}
              value={slug}
              onChange={(e) => setSlug(e.target.value)}
              placeholder="auto-generated from name"
            />
          </FieldGroup>

          <Actions>
            <Button type="button" variant="outline" onClick={onClose} disabled={isPending}>
              Cancel
            </Button>
            <Button
              type="submit"
              disabled={isPending || !name || isPathMissing}
            >
              {isPending ? 'Creating...' : 'Create'}
            </Button>
          </Actions>
        </Form>
      </DialogContent>
    </Dialog>
  )
}

interface EditLibraryDialogProps {
  library: Library | null
  onClose: () => void
  onSubmit: (data: { name: string; sortOrder: number }) => Promise<unknown> | void
  isPending: boolean
  unavailable?: boolean
  unauthorized?: boolean
}

export function EditLibraryDialog(props: EditLibraryDialogProps) {
  if (!props.library) return null

  return <EditLibraryForm key={props.library.publicId} {...props} library={props.library} />
}

type EditLibraryFormProps = Omit<EditLibraryDialogProps, 'library'> & {
  library: Library
}

function EditLibraryForm({ library, onClose, onSubmit, isPending, unavailable, unauthorized }: EditLibraryFormProps) {
  const draft = useDraft({
    identity: library.publicId,
    initialData: { name: library.name, sortOrder: library.sortOrder },
  })
  const { receive, revokeAccess, beginSave, completeSave, failSave } = draft
  const revokedSnapshot = useRef<Library | null>(null)
  const lastSnapshot = useRef(library)
  useEffect(() => subscribeOwnership(() => {
    revokedSnapshot.current = lastSnapshot.current
    revokeAccess()
  }), [revokeAccess])
  useEffect(() => {
    lastSnapshot.current = library
    if (unauthorized) {
      revokedSnapshot.current = library
      revokeAccess()
    } else if (revokedSnapshot.current !== library) {
      receive(unavailable ? null : { name: library.name, sortOrder: library.sortOrder })
    }
  }, [library, unavailable, unauthorized, receive, revokeAccess])

  const handleSubmit = async (e: FormEvent) => {
    e.preventDefault()
    const submission = beginSave()
    if (!submission) return
    const owner = captureOwnership()
    try {
      await onSubmit(submission.values)
      if (isCurrentOwnership(owner)) completeSave(submission)
    } catch {
      if (isCurrentOwnership(owner)) failSave(submission)
    }
  }

  return (
    <Dialog open={!!library} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Edit Library</DialogTitle>
          <DialogDescription>
            Update the library name and sort order.
          </DialogDescription>
        </DialogHeader>

        <Form onSubmit={handleSubmit}>
          {draft.status === 'conflict' && (
            <Conflict role="alert">
              <p>This library changed while you were editing.</p>
              <Button type="button" onClick={() => draft.resolveConflict('local')}>Keep my changes</Button>
              <Button type="button" onClick={() => draft.resolveConflict('server')}>Use server values</Button>
            </Conflict>
          )}
          {draft.status === 'unavailable' && <p role="alert">This library is unavailable. Your edits are retained.</p>}
          <FieldGroup>
            <Label>Name</Label>
            <Input
              value={draft.values.name ?? ''}
              onChange={(e) => draft.updateField('name', e.target.value)}
              required
            />
          </FieldGroup>

          <FieldGroup>
            <Label>Sort Order</Label>
            <Input
              type="number"
              value={draft.values.sortOrder ?? 0}
              onChange={(e) => draft.updateField('sortOrder', Number(e.target.value))}
            />
          </FieldGroup>

          {draft.status !== 'unavailable' && <InfoBox>
            <p>Slug: <MonoValue>/{library.slug}</MonoValue></p>
            <p>Path: <ContentText textRole="mono-sm" text={library.path ?? ''} /></p>
            <p>Type: <span className="capitalize">{library.type.replace('_', ' ')}</span></p>
          </InfoBox>}

          <Actions>
            <Button type="button" variant="outline" onClick={onClose} disabled={isPending}>
              Cancel
            </Button>
            <Button type="submit" disabled={isPending || !draft.canSave || !draft.values.name}>
              {isPending ? 'Saving...' : 'Save'}
            </Button>
          </Actions>
        </Form>
      </DialogContent>
    </Dialog>
  )
}

interface DeleteLibraryDialogProps {
  library: Library | null
  onClose: () => void
  onConfirm: () => void
  isPending: boolean
}

export function DeleteLibraryDialog({ library, onClose, onConfirm, isPending }: DeleteLibraryDialogProps) {
  if (!library) return null

  return (
    <Dialog open={!!library} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Delete Library</DialogTitle>
          <DialogDescription>
            Are you sure you want to delete <NameInDescription textRole="body" text={library.name} />?
            {library.kept
              ? " Its podcasts go with their episodes, their files and everybody's places in them."
              : ' This will also remove all associated albums and songs.'} This action cannot be undone.
          </DialogDescription>
        </DialogHeader>

        <DialogBody>
          <Actions style={{ marginTop: '1rem' }}>
            <Button variant="outline" onClick={onClose} disabled={isPending}>
              Cancel
            </Button>
            <Button variant="destructive" onClick={onConfirm} disabled={isPending}>
              {isPending ? 'Deleting...' : 'Delete'}
            </Button>
          </Actions>
        </DialogBody>
      </DialogContent>
    </Dialog>
  )
}

interface ScanLibraryDialogProps {
  library: Library | null
  onClose: () => void
  onConfirm: (rescan: boolean) => void
  isPending: boolean
}

export function ScanLibraryDialog(props: ScanLibraryDialogProps) {
  if (!props.library) return null

  return <ScanLibraryForm key={props.library.publicId} {...props} library={props.library} />
}

type ScanLibraryFormProps = Omit<ScanLibraryDialogProps, 'library'> & {
  library: Library
}

function ScanLibraryForm({ library, onClose, onConfirm, isPending }: ScanLibraryFormProps) {
  const [rescan, setRescan] = useState(false)

  const handleConfirm = () => {
    onConfirm(rescan)
  }

  return (
    <Dialog open={!!library} onOpenChange={(o) => !o && onClose()}>
      <DialogContent>
        <DialogHeader>
          <DialogTitle>Scan Library</DialogTitle>
          <DialogDescription>
            Start a scan for <NameInDescription textRole="body" text={library.name} />.
            {library.kept && ' Bånder looks for new episodes of all its podcasts.'}
          </DialogDescription>
        </DialogHeader>

        <DialogBody>
          {!library.kept && (
            <CheckboxLabel>
              <input
                type="checkbox"
                checked={rescan}
                onChange={(e) => setRescan(e.target.checked)}
              />
              <div>
                <p>Rescan all files</p>
                <p>
                  Re-read metadata from all files and update existing songs. Use this when new metadata fields have been added.
                </p>
              </div>
            </CheckboxLabel>
          )}

          <Actions style={{ marginTop: '1rem' }}>
            <Button variant="outline" onClick={onClose} disabled={isPending}>
              Cancel
            </Button>
            <Button onClick={handleConfirm} disabled={isPending}>
              {isPending ? 'Scanning...' : 'Start Scan'}
            </Button>
          </Actions>
        </DialogBody>
      </DialogContent>
    </Dialog>
  )
}
