import { useEffect, useLayoutEffect, useRef, type ReactNode } from 'react'
import styled from 'styled-components'
import { placeBar } from '@/features/reader/components/place-bar'
import type { Size } from '@/features/reader/lib/geometry'
import { NARROW_WINDOW } from '@/features/reader/lib/thresholds'
import { Button } from '@/shared/components/ui/button'
import { Sheet, SheetContent, SheetHeader, SheetTitle } from '@/shared/components/ui/sheet'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { ContentText } from '@/shared/typography'
import type { BookEventOf } from '../../../../../../book-view/src/index.ts'

export type BookNote = Omit<BookEventOf<'note'>, 'type'>

const DISTANCE = 12

const Panel = styled.div`
  position: absolute;
  top: 0;
  left: 0;
  display: flex;
  width: max-content;
  max-width: min(360px, calc(100% - 1rem));
  max-height: 50%;
  flex-direction: column;
  align-items: flex-start;
  gap: var(--space-sm);
  padding: var(--space-md);
  border: 1px solid var(--color-border);
  border-radius: var(--radius-lg);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
  box-shadow: 0 4px 24px rgb(0 0 0 / 0.4);
  outline: none;
`

const Paragraphs = styled.div`
  display: grid;
  gap: var(--space-sm);
  min-height: 0;
  position: relative;
  overflow-y: auto;
  overflow-wrap: anywhere;
`

const Paragraph = styled(ContentText)`
  margin: 0;
`

const NoteSheet = styled(SheetContent)`
  max-height: 50dvh;
  gap: var(--space-md);
  padding: var(--space-md);
  border-top: 1px solid var(--color-border);
  border-radius: var(--radius-xl) var(--radius-xl) 0 0;
`

const SheetHead = styled(SheetHeader)`
  padding: 0;
`

type Run = BookNote['content'][number][number]

function runOf({ text, bold, italic, raised }: Run, key: number): ReactNode {
  const inItalic = italic ? <em key={key}>{text}</em> : text
  const inBold = bold ? <strong key={key}>{inItalic}</strong> : inItalic

  return raised ? <sup key={key}>{inBold}</sup> : inBold
}

function NoteText({ content, language }: Pick<BookNote, 'content'> & { language: string | null }) {
  return (
    <Paragraphs>
      {content.map((runs, index) => (
        <Paragraph
          key={index}
          element="p"
          dir="auto"
          text={runs.map(({ text }) => text).join('')}
          language={language}
          textRole="body"
        >
          {runs.map(runOf)}
        </Paragraph>
      ))}
    </Paragraphs>
  )
}

interface NotePanelProps {
  note: BookNote
  language: string | null
  /** The room around the number of the note. */
  stage: Size
  onGo: () => void
  onClose: () => void
  /** Gives the focus back to the pages after a sheet, which returns it nowhere by itself. */
  onDone: () => void
}

/** What a note says, beside its number, and on a phone in a sheet from below. */
export function NotePanel({ note, language, stage, onGo, onClose, onDone }: NotePanelProps) {
  const isNarrow = useMediaQuery(NARROW_WINDOW)
  const panel = useRef<HTMLDivElement>(null)
  const title = `Note ${note.label}`.trim()

  useLayoutEffect(() => {
    if (!panel.current) return
    const { offsetWidth: width, offsetHeight: height } = panel.current
    const { x, y } = placeBar(note.box, { width, height }, stage, DISTANCE)
    panel.current.style.transform = `translate(${x}px, ${y}px)`
  })
  useEffect(() => panel.current?.focus({ preventScroll: true }), [note])

  if (isNarrow) {
    return (
      <Sheet open onOpenChange={open => { if (!open) onClose() }}>
        <NoteSheet
          side="bottom"
          dims={false}
          data-note=""
          aria-describedby={undefined}
          onCloseAutoFocus={event => {
            event.preventDefault()
            onDone()
          }}
        >
          <SheetHead><SheetTitle>{title}</SheetTitle></SheetHead>
          <NoteText content={note.content} language={language} />
          <Button variant="outline" onClick={onGo}>Go to the note</Button>
        </NoteSheet>
      </Sheet>
    )
  }

  return (
    <Panel ref={panel} role="group" aria-label={title} tabIndex={-1} data-note="">
      <NoteText content={note.content} language={language} />
      <Button variant="outline" size="sm" onClick={onGo}>Go to the note</Button>
    </Panel>
  )
}
