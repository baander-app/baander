import { useState } from 'react'
import styled from 'styled-components'
import { Pair } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { CorrectionField } from '@/shared/components/corrections/CorrectionField'
import { Textarea } from '@/shared/components/ui/textarea'
import { useCorrectBook } from '../../api/hooks'
import type { Book } from '../../api/types'
import { bookFieldProblems, bookFields, changedBookFields, type BookFields } from '../../lib/book-form'

const Names = styled(Textarea)`
  min-height: 3.75rem;
`

export function CorrectBookDialog({ book, ...dialog }: CorrectionProps & { book: Book }) {
  const [fields, setFields] = useState(() => bookFields(book))
  const correct = useCorrectBook()
  const problems = bookFieldProblems(fields)
  const correction = changedBookFields(book, fields)
  const field = (name: keyof BookFields) => ({
    value: fields[name],
    problem: problems[name],
    onChange: (value: string) => setFields(current => ({ ...current, [name]: value })),
  })

  return (
    <CorrectionDialog
      {...dialog}
      title="Correct details"
      description="What you change here stays, whatever the file says at the next scan. The file keeps what it has."
      submitLabel="Save"
      ready={Object.keys(problems).length === 0 && Object.keys(correction).length > 0}
      save={() => correct.mutateAsync({ bookId: book.publicId, correction })}
    >
      <CorrectionField label="Title" {...field('title')} />
      <CorrectionField label="Authors" control={Names} hint="One name on each line." {...field('authors')} />
      <Pair>
        <CorrectionField label="Series" {...field('series')} />
        <CorrectionField label="Number" inputMode="decimal" {...field('seriesNumber')} />
      </Pair>
    </CorrectionDialog>
  )
}
