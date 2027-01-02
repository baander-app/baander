import { Navigate, useParams } from 'react-router-dom'
import { BackButton } from '@/features/spoken-audio/components/BackButton'
import { Fact, Header, Names, Title } from '@/features/spoken-audio/components/header-styles'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageMessage } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { useBooks } from '../api/hooks'
import { BookAuthors } from '../components/BookAuthors'
import { BookCard } from '../components/BookCard'
import { BOOK_AUTHORS_ROUTE, BOOK_SERIES_ROUTE } from '../lib/book-routes'
import { bookCountText } from '../lib/book-text'
import type { BookListParams } from '../query-keys'

interface BooksOfGroupProps {
  name: string
  home: string
  /** What narrows the list to this author or series, and its order. */
  listed: Pick<BookListParams, 'author' | 'series' | 'sort'>
  none: string
}

function BooksOfGroup({ name, home, listed, none }: BooksOfGroupProps) {
  const { page, changePage, beyond } = usePageParam()
  useDocumentTitle(name)
  const books = useBooks({ page, limit: 50, ...listed })
  const outside = beyond(books.data?.meta)

  function renderBooks() {
    if (books.isPending) return <LoadingCards label="Loading books" />
    if (books.isLoadingError) return <RetryNotice message="Books could not be loaded." retry={books.refetch} />
    if (books.data.data.length === 0) return <PageMessage role="status">{none}</PageMessage>

    return (
      <>
        <CardGrid>
          {books.data.data.map(book => (
            <BookCard key={book.publicId} book={book} shows={listed.series === undefined ? 'series' : 'number'} />
          ))}
        </CardGrid>
        <Pager label="Pages of books" meta={books.data.meta} onPage={changePage} />
      </>
    )
  }

  if (outside) return <Navigate to={outside} replace />

  return (
    <Page>
      <Header>
        <BackButton home={home} />
        <Names>
          <Title text={name} textRole="title" element="h1" />
          {listed.series !== undefined && <span><BookAuthors authors={books.data?.data[0]?.authors ?? []} /></span>}
          {books.data && <Fact>{bookCountText(books.data.meta.total)}</Fact>}
        </Names>
      </Header>
      {renderBooks()}
    </Page>
  )
}

/** The books of an author by title. */
export function BookAuthorPage() {
  const { name = '' } = useParams<{ name: string }>()

  return (
    <BooksOfGroup
      key={name}
      name={name}
      home={BOOK_AUTHORS_ROUTE}
      listed={{ author: name }}
      none="No book in your libraries is by this author."
    />
  )
}

/** The books of a series, which the server lists by their number in it. */
export function BooksOfSeriesPage() {
  const { name = '' } = useParams<{ name: string }>()

  return (
    <BooksOfGroup
      key={name}
      name={name}
      home={BOOK_SERIES_ROUTE}
      listed={{ series: name }}
      none="No book in your libraries belongs to this series."
    />
  )
}
