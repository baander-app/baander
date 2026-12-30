import { useRef, useState } from 'react'
import styled from 'styled-components'
import { lengthText } from '@/features/spoken-audio/lib/listening'
import { Field, Hint } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { RetryNotice } from '@/shared/components/load-notices'
import { Input } from '@/shared/components/ui/input'
import { focusVisibleRing, noTextSelection } from '@/shared/theme'
import { useAdministeredAudiobook, useCorrectBook, useSplitBook } from '../../api/hooks'
import type { AdministeredAudiobook, BookFile, BookSummary } from '../../api/types'
import { fileCountText, fileName } from '../../lib/book-text'
import { FileRows, FileTexts } from '../BookFiles'

const Option = styled.div`
  ${noTextSelection}
  display: grid;
  grid-template-columns: auto minmax(0, 1fr);
  align-items: center;
  gap: var(--space-sm);
  height: 100%;
  border-radius: var(--radius-md);
  padding: 0 var(--space-sm);
  cursor: pointer;

  &:hover {
    background-color: var(--color-muted);
  }

  input {
    margin: 0;
    accent-color: var(--color-primary);
    ${focusVisibleRing}
  }
`

interface FileChoicesProps {
  files: readonly BookFile[]
  chosen: ReadonlySet<string>
  onChoose: (chosen: ReadonlySet<string>) => void
}

/**
 * The files with a checkbox each. With Shift a press covers all files from the one that was pressed
 * before; the row takes it, because Firefox does nothing for a press with Shift on a label.
 */
function FileChoices({ files, chosen, onChoose }: FileChoicesProps) {
  const before = useRef(0)

  function choose(index: number, withShift: boolean) {
    const isChosen = !chosen.has(files[index].publicId)
    const from = withShift ? before.current : index
    const covered = files.slice(Math.min(from, index), Math.max(from, index) + 1)
    const next = new Set(chosen)
    covered.forEach(({ publicId }) => isChosen ? next.add(publicId) : next.delete(publicId))
    before.current = index
    onChoose(next)
  }

  return (
    <FileRows label="Files of the new book" files={files} tabIndex={-1}>
      {(file, index, control) => (
        <Option onClick={event => choose(index, event.shiftKey)}>
          <input type="checkbox" aria-label={fileName(file)} checked={chosen.has(file.publicId)} readOnly {...control} />
          <FileTexts file={file} />
        </Option>
      )}
    </FileRows>
  )
}

export function SplitBookDialog({ book, ...dialog }: CorrectionProps & { book: BookSummary }) {
  const { data, isLoadingError, refetch } = useAdministeredAudiobook(book.publicId)
  const [chosen, setChosen] = useState<ReadonlySet<string>>(new Set())
  const [separate, setSeparate] = useState<AdministeredAudiobook | null>(null)
  const [title, setTitle] = useState('')
  const split = useSplitBook()
  const correct = useCorrectBook()

  // The files of the new book give it its title, which is often the one of the book they left.
  if (separate) {
    const entered = title.trim()

    return (
      <CorrectionDialog
        {...dialog}
        title="Name the new book"
        description={`The files are a book of their own now, with the title “${separate.title}”.`}
        submitLabel="Save title"
        cancelLabel="Keep title"
        ready={entered !== '' && entered !== separate.title}
        save={() => correct.mutateAsync({ bookId: separate.publicId, correction: { title: entered } })}
      >
        <Field>
          Title
          <Input autoFocus value={title} onChange={event => setTitle(event.target.value)} />
        </Field>
      </CorrectionDialog>
    )
  }

  const files = data?.data.files ?? []
  const leaving = files.filter(({ publicId }) => chosen.has(publicId))
  const extent = `${fileCountText(leaving.length)}, ${lengthText(leaving.reduce((sum, { durationMs }) => sum + durationMs, 0))}`

  return (
    <CorrectionDialog
      {...dialog}
      title="Split book"
      description={`Choose the files of “${book.title}” that are a book of their own.`}
      submitLabel="Split book"
      ready={leaving.length > 0 && leaving.length < files.length}
      confirmation={{
        description: `The new book gets ${extent}. “${book.title}” keeps ${fileCountText(files.length - leaving.length)} and its corrections. Where members stopped goes with the files.`,
      }}
      save={async () => {
        const answer = await split.mutateAsync({
          bookId: book.publicId,
          files: leaving.map(({ publicId }) => publicId),
        })
        setSeparate(answer)
        setTitle(answer.title)
      }}
      staysOpen
    >
      {isLoadingError && <RetryNotice message="The files could not be loaded." retry={refetch} />}
      {!data && !isLoadingError && <Hint role="status">Loading files…</Hint>}
      {files.length === 1 && <Hint>This book has one file, which cannot be split.</Hint>}
      {files.length > 1 && (
        <>
          <FileChoices files={files} chosen={chosen} onChoose={setChosen} />
          <Hint role="status">{leaving.length === 0 ? 'Hold Shift to choose all files between two.' : extent}</Hint>
        </>
      )}
    </CorrectionDialog>
  )
}
