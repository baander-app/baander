import { useId, useState } from 'react'
import styled from 'styled-components'
import { Field, Hint } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { RetryNotice } from '@/shared/components/load-notices'
import { Input } from '@/shared/components/ui/input'
import { Textarea } from '@/shared/components/ui/textarea'
import { useAdministeredAudiobook, useCorrectBook } from '../../api/hooks'
import type { BookSummary } from '../../api/types'
import { bookFieldProblems, bookFields, changedBookFields, type BookFields } from '../../lib/book-form'

const Problem = styled(Hint)`
  color: var(--color-destructive);
`

const Fields = styled.div`
  display: grid;
  gap: var(--space-md);
  min-width: 0;

  @media (min-width: 640px) {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    align-items: start;
  }
`

const Cell = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
`

const Pair = styled.div`
  display: grid;
  grid-template-columns: minmax(0, 1fr) 5.5rem;
  align-items: start;
  gap: var(--space-sm);
`

const Names = styled(Textarea)`
  min-height: 3.75rem;
`

const Description = styled(Textarea)`
  min-height: 8rem;
`

const Wide = styled.div`
  @media (min-width: 640px) {
    grid-column: 1 / -1;
  }
`

interface BookFieldProps {
  label: string
  value: string
  problem?: string
  hint?: string
  /** Several lines instead of one. */
  control?: typeof Textarea
  inputMode?: 'numeric' | 'decimal'
  onChange: (value: string) => void
}

function BookField({ label, value, problem, hint, control, inputMode, onChange }: BookFieldProps) {
  const noteId = useId()
  const attributes = {
    value,
    'aria-invalid': problem !== undefined,
    'aria-describedby': problem ?? hint ? noteId : undefined,
    onChange: (event: { target: { value: string } }) => onChange(event.target.value),
  }
  const Lines = control

  return (
    <Cell>
      <Field>
        {label}
        {Lines ? <Lines {...attributes} /> : <Input {...attributes} autoComplete="off" inputMode={inputMode} />}
      </Field>
      {problem ? <Problem id={noteId}>{problem}</Problem> : hint && <Hint id={noteId}>{hint}</Hint>}
    </Cell>
  )
}

export function CorrectBookDialog({ book, ...dialog }: CorrectionProps & { book: BookSummary }) {
  const { data, isLoadingError, refetch } = useAdministeredAudiobook(book.publicId)
  const [entered, setEntered] = useState<Partial<BookFields>>({})
  const correct = useCorrectBook()
  const stored = data?.data
  const fields = stored && { ...bookFields(stored), ...entered }
  const problems = fields ? bookFieldProblems(fields) : {}
  const correction = stored && fields ? changedBookFields(stored, fields) : {}
  const field = (name: keyof BookFields) => ({
    value: fields?.[name] ?? '',
    problem: problems[name],
    onChange: (value: string) => setEntered(current => ({ ...current, [name]: value })),
  })

  return (
    <CorrectionDialog
      {...dialog}
      size="wide"
      title="Correct details"
      description="What you change here stays, whatever the files say at the next scan. The files keep what they have."
      submitLabel="Save"
      ready={Object.keys(problems).length === 0 && Object.keys(correction).length > 0}
      save={() => correct.mutateAsync({ bookId: book.publicId, correction })}
    >
      {isLoadingError && <RetryNotice message="The details could not be loaded." retry={refetch} />}
      {!fields && !isLoadingError && <Hint role="status">Loading details…</Hint>}
      {fields && (
        <Fields>
          <BookField label="Title" {...field('title')} />
          <BookField label="Subtitle" {...field('subtitle')} />
          <BookField label="Authors" control={Names} hint="One name on each line." {...field('authors')} />
          <BookField label="Narrators" control={Names} hint="One name on each line." {...field('narrators')} />
          <Pair>
            <BookField label="Series" {...field('series')} />
            <BookField label="Place" inputMode="decimal" {...field('seriesPlace')} />
          </Pair>
          <Pair>
            <BookField label="Publisher" {...field('publisher')} />
            <BookField label="Year" inputMode="numeric" {...field('year')} />
          </Pair>
          <Wide>
            <BookField label="Description" control={Description} {...field('description')} />
          </Wide>
        </Fields>
      )}
    </CorrectionDialog>
  )
}
