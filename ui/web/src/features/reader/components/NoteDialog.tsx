import { useId, useState, type FormEvent, type ReactNode } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/shared/components/ui/dialog'
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/shared/components/ui/sheet'
import { Textarea } from '@/shared/components/ui/textarea'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { textRole } from '@/shared/theme'
import { markRefusal } from '../lib/mark-notices'
import { MAX_NOTE_LENGTH } from '../lib/marks'
import { NARROW_WINDOW } from '../lib/thresholds'

const Form = styled.form`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
`

const Field = styled.label`
  display: grid;
  gap: var(--space-xs);
  ${textRole('body-sm')}
`

const NoteText = styled(Textarea)`
  ${textRole('body')}
  min-height: 8rem;
  max-height: 50dvh;
  field-sizing: content;
  border-color: var(--color-input-boundary);
`

const Problem = styled.p`
  ${textRole('body-sm')}
  margin: 0;
  color: var(--color-destructive);
`

const NoteSheet = styled(SheetContent)`
  gap: var(--space-md);
  padding: var(--space-md);
  border-radius: var(--radius-xl) var(--radius-xl) 0 0;
`

const SheetHead = styled(SheetHeader)`
  padding: 0;
`

/** What the note belongs to, which the dialog can cover. */
const Passage = styled.blockquote`
  ${textRole('body')}
  display: -webkit-box;
  overflow: hidden;
  margin: 0;
  padding-left: var(--space-sm);
  border-left: 3px solid var(--color-border);
  color: var(--color-muted-foreground);
  overflow-wrap: anywhere;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 4;
`

interface FrameProps {
  title: string
  /** The element that describes what the note belongs to. */
  describedBy: string | undefined
  overPages: boolean
  /** Whether a press outside would throw typed words away. */
  changed: boolean
  onClose: () => void
  restoreFocus: () => void
  children: ReactNode
}

/** A dialog, and on a phone a sheet from below. */
function Frame({ title, describedBy, overPages, changed, onClose, restoreFocus, children }: FrameProps) {
  const narrow = useMediaQuery(NARROW_WINDOW)
  const onOpenChange = (open: boolean) => { if (!open) onClose() }
  const content = {
    'aria-describedby': describedBy,
    dims: !overPages,
    onInteractOutside: (event: Event) => { if (changed) event.preventDefault() },
    onCloseAutoFocus: (event: Event) => {
      event.preventDefault()
      restoreFocus()
    },
  }

  if (narrow) {
    return (
      <Sheet open onOpenChange={onOpenChange}>
        <NoteSheet side="bottom" {...content}>
          <SheetHead><SheetTitle>{title}</SheetTitle></SheetHead>
          {children}
        </NoteSheet>
      </Sheet>
    )
  }

  return (
    <Dialog open onOpenChange={onOpenChange}>
      <DialogContent {...content}>
        <DialogHeader><DialogTitle>{title}</DialogTitle></DialogHeader>
        {children}
      </DialogContent>
    </Dialog>
  )
}

interface NoteDialogProps {
  /** The name of the place, such as "Page 12". */
  title: string
  note: string
  /** The words that the note belongs to, and null for a bookmark. */
  passage: string | null
  /** Whether it stands over open pages, which stay as they are. */
  overPages?: boolean
  /** What is said when the server does not tell why it refused. */
  unexplained?: string
  save: (note: string) => Promise<unknown>
  onClose: () => void
  restoreFocus: () => void
}

/** Writes the note of a mark. A refused note stays in the field. */
export function NoteDialog({
  title,
  note,
  passage,
  overPages = false,
  unexplained = 'The note could not be saved. Try again.',
  save,
  onClose,
  restoreFocus,
}: NoteDialogProps) {
  const [text, setText] = useState(note)
  const [saving, setSaving] = useState(false)
  const [refusal, setRefusal] = useState<string | null>(null)
  const problemId = useId()
  const passageId = useId()
  const tooLong = [...text].length > MAX_NOTE_LENGTH
  const problem = tooLong ? 'A note holds 2,000 characters. Shorten it to save it.' : refusal

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (tooLong || saving) return
    setSaving(true)
    setRefusal(null)
    try {
      await save(text)
      onClose()
    } catch (error) {
      setRefusal(markRefusal(error, unexplained))
      setSaving(false)
    }
  }

  return (
    <Frame
      title={title}
      describedBy={passage === null ? undefined : passageId}
      overPages={overPages}
      changed={text !== note}
      onClose={onClose}
      restoreFocus={restoreFocus}
    >
      <Form onSubmit={submit}>
        {passage !== null && <Passage id={passageId} dir="auto">{passage}</Passage>}
        <Field>
          Note
          <NoteText
            value={text}
            rows={5}
            aria-invalid={problem !== null}
            aria-describedby={problem ? problemId : undefined}
            onChange={event => setText(event.currentTarget.value)}
            onFocus={({ currentTarget }) => currentTarget.setSelectionRange(text.length, text.length)}
          />
        </Field>
        {problem && <Problem id={problemId} role="alert">{problem}</Problem>}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          {/* A disabled button would lose the focus, which a refusal needs here. */}
          <Button type="submit" disabled={tooLong} aria-disabled={saving}>{saving ? 'Saving…' : 'Save'}</Button>
        </DialogFooter>
      </Form>
    </Frame>
  )
}
