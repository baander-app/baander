import { Navigate, useSearchParams } from 'react-router-dom'
import styled from 'styled-components'
import { MAX_QUERY_LENGTH } from '@/features/reader/lib/search-words'
import { HorizontalScrollRow } from '@/shared/components/horizontal-scroll-row'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageHeader, PageMessage, PageTitle, Section, SectionTitle } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { SearchForm } from '@/shared/components/search-form'
import { Button } from '@/shared/components/ui/button'
import { SortSelect } from '@/shared/components/ui/sort-select'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { touchSize } from '@/shared/theme'
import { useBookAuthors, useBooks, useBookSeries, useContinueBooks } from '../api/hooks'
import type { BookOrder } from '../api/types'
import { BookCard, ContinueBookCard } from '../components/BookCard'
import { BookGroupCard } from '../components/BookGroupCard'
import { BookShelf } from '../components/BookShelf'
import { BOOK_AUTHORS_ROUTE, BOOK_SERIES_ROUTE, bookAuthorRoute, bookSeriesRoute } from '../lib/book-routes'

const UNFINISHED = { page: 1, limit: 50 }
const FIRST_GROUPS = { page: 1, limit: 12 }
const BOOKS_PER_PAGE = 50

const ORDERS: { value: BookOrder; label: string }[] = [
  { value: 'title_asc', label: 'Title' },
  { value: 'author_asc', label: 'Author' },
  { value: 'added_desc', label: 'Recently added' },
]

const RowItem = styled.div`
  display: grid;
  flex: 0 0 9.5rem;
  min-width: 0;
`

const Tools = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);

  > button { ${touchSize} }
`

/** What the member is reading. A shelf that would be empty is not there. */
function ContinueShelf() {
  const { data, isLoadingError, refetch } = useContinueBooks(UNFINISHED)
  if (isLoadingError) {
    return (
      <BookShelf id="continue-books" title="Continue reading">
        <RetryNotice message="The books you are reading could not be loaded." retry={refetch} />
      </BookShelf>
    )
  }
  if (!data || data.data.length === 0) return null

  return (
    <BookShelf id="continue-books" title="Continue reading">
      <HorizontalScrollRow>
        {data.data.map(book => <RowItem key={book.publicId}><ContinueBookCard book={book} /></RowItem>)}
      </HorizontalScrollRow>
    </BookShelf>
  )
}

interface GroupShelfProps {
  id: string
  title: string
  all: { label: string; route: string }
  groups: ReturnType<typeof useBookAuthors>
  routeOf: (name: string) => string
}

/** Not every library has series, so a shelf of groups is there only when there is one. */
function GroupShelf({ groups: { data, isLoadingError, refetch }, routeOf, ...shelf }: GroupShelfProps) {
  if (isLoadingError) {
    return <BookShelf {...shelf}><RetryNotice message={`${shelf.title} could not be loaded.`} retry={refetch} /></BookShelf>
  }
  if (!data || data.data.length === 0) return null

  return (
    <BookShelf {...shelf} all={data.meta.total > data.data.length ? shelf.all : undefined}>
      <HorizontalScrollRow>
        {data.data.map(group => (
          <RowItem key={group.name}><BookGroupCard group={group} route={routeOf(group.name)} /></RowItem>
        ))}
      </HorizontalScrollRow>
    </BookShelf>
  )
}

function Shelves() {
  const authors = useBookAuthors(FIRST_GROUPS)
  const series = useBookSeries(FIRST_GROUPS)

  return (
    <>
      <ContinueShelf />
      <GroupShelf
        id="book-authors"
        title="Authors"
        all={{ label: 'All authors', route: BOOK_AUTHORS_ROUTE }}
        groups={authors}
        routeOf={bookAuthorRoute}
      />
      <GroupShelf
        id="book-series"
        title="Series"
        all={{ label: 'All series', route: BOOK_SERIES_ROUTE }}
        groups={series}
        routeOf={bookSeriesRoute}
      />
    </>
  )
}

function noBooks(query: string, lovedOnly: boolean): string {
  if (query !== '') return 'No book has these words in its title, its series or the names of its authors.'
  if (lovedOnly) return 'You have no favorite books yet.'

  return 'No books yet. They appear here after a library scan.'
}

/** The books of the member: what they are reading, then authors, series and all titles. */
export function BookShelvesPage() {
  const [params, setParams] = useSearchParams()
  const { page, changePage, beyond } = usePageParam()
  const query = params.get('q') ?? ''
  const lovedOnly = params.get('loved') === 'true'
  const { value: sort } = ORDERS.find(({ value }) => value === params.get('sort')) ?? ORDERS[0]
  const books = useBooks({
    page,
    limit: BOOKS_PER_PAGE,
    sort,
    ...(query !== '' && { q: query }),
    ...(lovedOnly && { loved: true }),
  })
  const outside = beyond(books.data?.meta)

  /** Another list begins at its first page. */
  function change(name: 'q' | 'sort' | 'loved', value: string) {
    const next = new URLSearchParams(params)
    next.delete('page')
    if (value === '') next.delete(name)
    else next.set(name, value)
    setParams(next)
  }

  function renderBooks() {
    if (books.isPending) return <LoadingCards label="Loading books" />
    if (books.isLoadingError) return <RetryNotice message="Books could not be loaded." retry={books.refetch} />
    if (books.data.data.length === 0) return <PageMessage role="status">{noBooks(query, lovedOnly)}</PageMessage>

    return (
      <>
        <CardGrid>{books.data.data.map(book => <BookCard key={book.publicId} book={book} />)}</CardGrid>
        <Pager label="Pages of books" meta={books.data.meta} onPage={changePage} />
      </>
    )
  }

  if (outside) return <Navigate to={outside} replace />

  return (
    <Page>
      <PageHeader>
        <PageTitle>Books</PageTitle>
        <SearchForm
          label="Search books"
          field="Title, author or series"
          query={query}
          maxLength={MAX_QUERY_LENGTH}
          onSearch={words => change('q', words)}
        />
      </PageHeader>
      {page === 1 && query === '' && !lovedOnly && <Shelves />}
      <Section aria-labelledby="all-books">
        <PageHeader>
          <SectionTitle id="all-books">All titles</SectionTitle>
          <Tools>
            <Button
              variant={lovedOnly ? 'secondary' : 'ghost'}
              size="sm"
              aria-pressed={lovedOnly}
              onClick={() => change('loved', lovedOnly ? '' : 'true')}
            >
              Favorites
            </Button>
            <SortSelect
              options={ORDERS}
              value={sort}
              onChange={value => change('sort', value === ORDERS[0].value ? '' : value)}
            />
          </Tools>
        </PageHeader>
        {renderBooks()}
      </Section>
    </Page>
  )
}
