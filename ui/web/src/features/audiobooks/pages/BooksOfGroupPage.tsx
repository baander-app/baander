import { Navigate, useParams } from 'react-router-dom'
import { BackButton } from '@/features/spoken-audio/components/BackButton'
import { Fact, Header, Names, Title } from '@/features/spoken-audio/components/header-styles'
import { LoadingCovers } from '@/features/spoken-audio/components/LoadingCovers'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageMessage } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { useAudiobooks } from '../api/hooks'
import { AuthorLinks } from '../components/AuthorLinks'
import { BookCard } from '../components/BookCard'
import { AUTHORS_ROUTE, SERIES_ROUTE } from '../lib/audiobook-routes'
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
  const books = useAudiobooks({ page, limit: 50, ...listed })
  const outside = beyond(books.data?.meta)

  function renderBooks() {
    if (books.isPending) return <LoadingCovers label="Loading audiobooks" />
    if (books.isLoadingError) return <RetryNotice message="Audiobooks could not be loaded." retry={books.refetch} />
    if (books.data.data.length === 0) return <PageMessage role="status">{none}</PageMessage>

    return (
      <>
        <CardGrid>
          {books.data.data.map(book => (
            <BookCard key={book.publicId} book={book} shows={listed.series === undefined ? 'series' : 'place'} />
          ))}
        </CardGrid>
        <Pager label="Pages of audiobooks" meta={books.data.meta} onPage={changePage} />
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
          {listed.series !== undefined && <span><AuthorLinks authors={books.data?.data[0]?.authors ?? []} /></span>}
          {books.data && <Fact>{bookCountText(books.data.meta.total)}</Fact>}
        </Names>
      </Header>
      {renderBooks()}
    </Page>
  )
}

/** The books of an author, those of each series together. */
export function AuthorPage() {
  const { name = '' } = useParams<{ name: string }>()

  return (
    <BooksOfGroup
      key={name}
      name={name}
      home={AUTHORS_ROUTE}
      listed={{ author: name, sort: 'author_asc' }}
      none="No audiobook in your libraries is by this author."
    />
  )
}

/** The books of a series, which the server lists by their place in it. */
export function SeriesPage() {
  const { name = '' } = useParams<{ name: string }>()

  return (
    <BooksOfGroup
      key={name}
      name={name}
      home={SERIES_ROUTE}
      listed={{ series: name }}
      none="No audiobook in your libraries belongs to this series."
    />
  )
}
