import { Navigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { DirectorBrowseLayout } from '@/features/catalog/components/DirectorBrowseLayout'
import { LoadingCovers } from '@/features/spoken-audio/components/LoadingCovers'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { PageMessage } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { SortSelect } from '@/shared/components/ui/sort-select'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { useAudiobooks } from '../api/hooks'
import type { BookOrder } from '../api/types'
import { BookCard } from '../components/BookCard'

const ORDERS: { value: BookOrder; label: string }[] = [
  { value: 'title_asc', label: 'Title' },
  { value: 'author_asc', label: 'Author' },
  { value: 'added_desc', label: 'Recently added' },
]

const Results = styled.div`
  display: grid;
  gap: var(--space-xl);
`

const Order = styled.div`
  margin-bottom: var(--space-md);
`

export function BooksPage() {
  const [params, setParams] = useSearchParams()
  const { page, changePage, beyond } = usePageParam()
  const query = params.get('q') ?? ''
  const { value: sort } = ORDERS.find(({ value }) => value === params.get('sort')) ?? ORDERS[0]
  const books = useAudiobooks({ page, limit: 50, sort, ...(query === '' ? {} : { q: query }) })
  const outside = beyond(books.data?.meta)

  /** Another list begins at its first page. */
  function change(name: 'q' | 'sort', value: string) {
    const next = new URLSearchParams(params)
    next.delete('page')
    if (value === '') next.delete(name)
    else next.set(name, value)
    setParams(next)
  }

  function renderBooks() {
    if (books.isPending) return <LoadingCovers label="Loading audiobooks" />
    if (books.isLoadingError) return <RetryNotice message="Audiobooks could not be loaded." retry={books.refetch} />
    if (books.data.data.length === 0) {
      return (
        <PageMessage role="status">
          {query === ''
            ? 'No audiobooks yet. They appear here after a library scan.'
            : 'No audiobook has these words in its title, its series or the names of its authors and narrators.'}
        </PageMessage>
      )
    }

    return (
      <Results>
        <CardGrid>{books.data.data.map(book => <BookCard key={book.publicId} book={book} />)}</CardGrid>
        <Pager label="Pages of audiobooks" meta={books.data.meta} onPage={changePage} />
      </Results>
    )
  }

  if (outside) return <Navigate to={outside} replace />

  return (
    <DirectorBrowseLayout
      title="All audiobooks"
      query={query}
      searchLabel="Search audiobooks"
      onSearch={value => change('q', value)}
    >
      <Order><SortSelect options={ORDERS} value={sort} onChange={value => change('sort', value)} /></Order>
      {renderBooks()}
    </DirectorBrowseLayout>
  )
}
