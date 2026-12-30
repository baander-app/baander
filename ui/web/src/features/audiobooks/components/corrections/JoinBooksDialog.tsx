import { useId, useState } from 'react'
import styled from 'styled-components'
import { lengthText } from '@/features/spoken-audio/lib/listening'
import { Choice, Choices } from '@/shared/components/corrections/Choices'
import { Field, Hint } from '@/shared/components/corrections/correction-styles'
import { CorrectionDialog, type CorrectionProps } from '@/shared/components/corrections/CorrectionDialog'
import { RetryNotice } from '@/shared/components/load-notices'
import { Input } from '@/shared/components/ui/input'
import { useDebouncedValue } from '@/shared/hooks/use-debounced-value'
import { textRole } from '@/shared/theme'
import { ContentText, ContentTextList } from '@/shared/typography'
import { useAudiobooks, useJoinBooks } from '../../api/hooks'
import type { BookSummary } from '../../api/types'
import { BookCover } from '../BookCover'

const SEARCH_DELAY_MS = 200
const SHOWN = 20

const Texts = styled.span`
  display: grid;
  min-width: 0;
  padding-block: var(--space-xs);
`

const Authors = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Staying = styled.div`
  display: grid;
  grid-template-columns: 5rem minmax(0, 1fr);
  align-items: center;
  gap: var(--space-md);
`

const Cover = styled(BookCover)`
  border-radius: var(--radius-sm);
`

function NamedBook({ title, authors }: Pick<BookSummary, 'title' | 'authors'>) {
  return (
    <Texts>
      <ContentText text={title} textRole="body-sm" />
      {authors.length > 0 && <Authors><ContentTextList names={authors} textRole="caption" /></Authors>}
    </Texts>
  )
}

export function JoinBooksDialog({ book, ...dialog }: CorrectionProps & { book: BookSummary }) {
  const group = useId()
  const [entered, setEntered] = useState('')
  const [joined, setJoined] = useState<BookSummary | null>(null)
  const query = useDebouncedValue(entered.trim(), SEARCH_DELAY_MS)
  const join = useJoinBooks()
  const books = useAudiobooks({
    page: 1,
    limit: SHOWN,
    library: book.libraryPublicId,
    ...(query === '' ? {} : { q: query }),
  })
  const others = books.data?.data.filter(({ publicId }) => publicId !== book.publicId) ?? []
  const total = books.data?.meta.total ?? 0

  /** The chosen book would go out of sight with the list. */
  function find(value: string) {
    setEntered(value)
    setJoined(null)
  }

  return (
    <CorrectionDialog
      {...dialog}
      title="Join with another book"
      description={`Choose the book of the same library whose files belong to “${book.title}”.`}
      submitLabel="Join books"
      ready={joined !== null}
      confirmation={{
        description: joined === null ? '' : `The files of “${joined.title}”, and where members stopped in them, move into the book below, which keeps its title and cover. “${joined.title}” then leaves the list, and what was corrected in it is lost.`,
        content: (
          <Staying role="group" aria-label="The book that stays">
            <Cover source={book.coverUrl} />
            <NamedBook {...book} />
          </Staying>
        ),
      }}
      save={() => joined ? join.mutateAsync({ bookId: book.publicId, joined: joined.publicId }) : Promise.resolve()}
    >
      <Field>
        Find the other book
        <Input value={entered} onChange={event => find(event.target.value)} />
      </Field>
      {books.isLoadingError && <RetryNotice message="Audiobooks could not be loaded." retry={books.refetch} />}
      <Choices legend="Join with">
        {others.map(other => (
          <Choice
            key={other.publicId}
            name={group}
            chosen={joined?.publicId === other.publicId}
            detail={lengthText(other.durationMs)}
            onChoose={() => setJoined(other)}
          >
            <NamedBook {...other} />
          </Choice>
        ))}
        {books.isPending && <Hint role="status">Loading audiobooks…</Hint>}
        {books.data && others.length === 0 && (
          <Hint>{query === '' ? 'This library has no other audiobook.' : 'No other audiobook of this library has these words.'}</Hint>
        )}
      </Choices>
      {total > SHOWN && <Hint>These are the first {SHOWN} of {total} audiobooks. Enter words to find another one.</Hint>}
    </CorrectionDialog>
  )
}
