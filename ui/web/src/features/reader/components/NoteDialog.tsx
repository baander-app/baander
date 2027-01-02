import { useContext, useId, useRef, useState, type FormEvent, type KeyboardEvent, type ReactNode } from 'react'
import styled, { css } from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/shared/components/ui/dialog'
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/shared/components/ui/sheet'
import { Textarea } from '@/shared/components/ui/textarea'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { textRole, touchSize } from '@/shared/theme'
import { markRefusal } from '../lib/mark-notices'
import { MAX_NOTE_LENGTH } from '../lib/marks'
import { NoteDrafts } from '../lib/note-drafts'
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

const Draft = styled.div`
  ${textRole('body-sm')}
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  column-gap: var(--space-sm);
  color: var(--color-muted-foreground);

  > button { ${touchSize} }
`

/** Stands apart from the two that close the dialog, and behind them for the Tab key, which leads from the field to them. */
const Remove = styled(Button)`
  order: -1;
  @media (min-width: 640px) { margin-inline-end: auto; }
`

const NoteSheet = styled(SheetContent)`
  gap: var(--space-md);
  padding: var(--space-md);
  border-radius: var(--radius-xl) var(--radius-xl) 0 0;
`

/** The button that closes stands beside the title, which can be the long name of a chapter. */
const besideClose = css`
  padding-inline-end: 2rem;

  @media (pointer: coarse) { padding-inline-end: 2.5rem; }
`

const SheetHead = styled(SheetHeader)`
  padding: 0;
  ${besideClose}
`

const DialogHead = styled(DialogHeader)`
  ${besideClose}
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
        <DialogHead><DialogTitle>{title}</DialogTitle></DialogHead>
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
  /** What the note belongs to, among all notes that the open reader or list can show. */
  draftKey: string
  /** Takes the mark away together with its note. */
  remove?: { label: string; run: () => void }
  /** What is said when the server does not tell why it refused. */
  unexplained?: string
  save: (note: string) => Promise<unknown>
  onClose: () => void
  restoreFocus: () => void
}

/** Writes the note of a mark. A refused note stays in the field, and one that was not saved is there again the next time. */
export function NoteDialog({
  title,
  note,
  passage,
  overPages = false,
  draftKey,
  remove,
  unexplained = 'The note could not be saved. Try again.',
  save,
  onClose,
  restoreFocus,
}: NoteDialogProps) {
  const drafts = useContext(NoteDrafts)
  const field = useRef<HTMLTextAreaElement>(null)
  const [draft, setDraft] = useState(() => drafts?.get(draftKey) ?? null)
  const [text, setText] = useState(draft ?? note)
  const [saving, setSaving] = useState(false)
  const [refusal, setRefusal] = useState<string | null>(null)
  const problemId = useId()
  const passageId = useId()
  const draftId = useId()
  const tooLong = [...text].length > MAX_NOTE_LENGTH
  const problem = tooLong ? 'A note holds 2,000 characters. Shorten it to save it.' : refusal

  const write = (words: string) => {
    setText(words)
    if (words === note) drafts?.delete(draftKey)
    else drafts?.set(draftKey, words)
  }

  const submit = async (event: FormEvent) => {
    event.preventDefault()
    if (tooLong || saving) return
    setSaving(true)
    setRefusal(null)
    try {
      await save(text)
      drafts?.delete(draftKey)
      onClose()
    } catch (error) {
      setRefusal(markRefusal(error, unexplained))
      setSaving(false)
    }
  }

  const saveByKey = (event: KeyboardEvent<HTMLFormElement>) => {
    if (event.key !== 'Enter' || !(event.ctrlKey || event.metaKey) || event.nativeEvent.isComposing) return
    event.preventDefault()
    event.currentTarget.requestSubmit()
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
      <Form onSubmit={submit} onKeyDown={saveByKey}>
        {passage !== null && <Passage id={passageId} dir="auto">{passage}</Passage>}
        <Field>
          Note
          <NoteText
            ref={field}
            value={text}
            rows={5}
            aria-invalid={problem !== null}
            aria-describedby={[draft !== null && draftId, problem && problemId].filter(Boolean).join(' ') || undefined}
            onChange={event => write(event.currentTarget.value)}
            onFocus={({ currentTarget }) => currentTarget.setSelectionRange(text.length, text.length)}
          />
        </Field>
        {draft !== null && (
          <Draft>
            <span id={draftId}>These words are not saved yet.</span>
            <Button
              type="button"
              variant="link"
              size="sm"
              onClick={() => {
                write(note)
                setDraft(null)
                field.current?.focus()
              }}
            >
              Discard them
            </Button>
          </Draft>
        )}
        {problem && <Problem id={problemId} role="alert">{problem}</Problem>}
        <DialogFooter>
          <Button type="button" variant="outline" onClick={onClose}>Cancel</Button>
          {/* A disabled button would lose the focus, which a refusal needs here. */}
          <Button type="submit" disabled={tooLong} aria-disabled={saving} aria-keyshortcuts="Control+Enter Meta+Enter">
            {saving ? 'Saving…' : 'Save'}
          </Button>
          {remove && (
            <Remove
              type="button"
              variant="ghost"
              onClick={() => {
                drafts?.delete(draftKey)
                onClose()
                remove.run()
              }}
            >
              {remove.label}
            </Remove>
          )}
        </DialogFooter>
      </Form>
    </Frame>
  )
}
