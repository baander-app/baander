import styled from 'styled-components'
import { useContinueBooks } from '@/features/books/api/hooks'
import { ContinueBookCard } from '@/features/books/components/BookCard'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { PageMessage } from '@/shared/components/page-layout'
import { useContinueReading } from '../api/hooks'
import { useReadingKinds } from '../hooks/use-reading-kinds'
import { ContinueReadingCard } from './IssueCard'

const UNFINISHED = { page: 1, limit: 50 }

const RowItem = styled.div`
  display: grid;
  flex: 0 0 9.5rem;
  min-width: 0;
`

/** The issues and books that the member has not finished, the last read first. */
export function ContinueReading() {
  const { books: hasBooks } = useReadingKinds()
  const issues = useContinueReading(UNFINISHED)
  const books = useContinueBooks(UNFINISHED, hasBooks)

  if (issues.isPending || (hasBooks && books.isPending)) return <LoadingCards label="Loading what you are reading" />
  if (issues.isLoadingError || books.isLoadingError) {
    const retry = () => Promise.all([issues, books].filter(({ isError }) => isError).map(({ refetch }) => refetch()))
    return <RetryNotice message="What you are reading could not be loaded." retry={retry} />
  }
  const started = [
    ...issues.data.data.map(issue => ({
      id: issue.publicId,
      readAt: issue.reading.updatedAt,
      card: <ContinueReadingCard issue={issue} />,
    })),
    ...(books.data?.data ?? []).map(book => ({
      id: book.publicId,
      readAt: book.reading.updatedAt,
      card: <ContinueBookCard book={book} />,
    })),
  ].sort((one, other) => Date.parse(other.readAt ?? '') - Date.parse(one.readAt ?? '') || 0)
  if (started.length === 0) return <PageMessage>Nothing to continue yet.</PageMessage>

  return (
    <HorizontalScrollRow>
      {started.map(({ id, card }) => <RowItem key={id}>{card}</RowItem>)}
    </HorizontalScrollRow>
  )
}
