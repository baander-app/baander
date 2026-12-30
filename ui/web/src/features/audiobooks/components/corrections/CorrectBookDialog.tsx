import { useState } from 'react'
import styled from 'styled-components'
import { Fields, Hint, Pair, Wide } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { CorrectionField } from '@/shared/components/corrections/CorrectionField'
import { RetryNotice } from '@/shared/components/load-notices'
import { Textarea } from '@/shared/components/ui/textarea'
import { useAdministeredAudiobook, useCorrectBook } from '../../api/hooks'
import type { BookSummary } from '../../api/types'
import { bookFieldProblems, bookFields, changedBookFields, type BookFields } from '../../lib/book-form'

const Names = styled(Textarea)`
  min-height: 3.75rem;
`

const Description = styled(Textarea)`
  min-height: 8rem;
`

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
          <CorrectionField label="Title" {...field('title')} />
          <CorrectionField label="Subtitle" {...field('subtitle')} />
          <CorrectionField label="Authors" control={Names} hint="One name on each line." {...field('authors')} />
          <CorrectionField label="Narrators" control={Names} hint="One name on each line." {...field('narrators')} />
          <Pair>
            <CorrectionField label="Series" {...field('series')} />
            <CorrectionField label="Place" inputMode="decimal" {...field('seriesPlace')} />
          </Pair>
          <Pair>
            <CorrectionField label="Publisher" {...field('publisher')} />
            <CorrectionField label="Year" inputMode="numeric" {...field('year')} />
          </Pair>
          <Wide>
            <CorrectionField label="Description" control={Description} {...field('description')} />
          </Wide>
        </Fields>
      )}
    </CorrectionDialog>
  )
}
