import { useNavigate, useParams } from 'react-router-dom'
import styled from 'styled-components'
import { useIsAdmin } from '@/features/auth/hooks/use-admin-check'
import { FavoriteButton } from '@/features/catalog/components/FavoriteToggle'
import { useContextPanelStore } from '@/features/layout/stores/context-panel-store'
import { PrintedCover } from '@/features/reader/components/PrintedCover'
import { ReadLink } from '@/features/reader/components/ReadLink'
import { BackButton } from '@/features/spoken-audio/components/BackButton'
import { Fact, Names, Title } from '@/features/spoken-audio/components/header-styles'
import { LoadingItem } from '@/features/spoken-audio/components/LoadingItem'
import { HeaderActions, ItemHeader, ItemLayout } from '@/features/spoken-audio/components/page-styles'
import { useDetailsBeside } from '@/features/spoken-audio/hooks/use-details-beside'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { Page, PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { touchSize } from '@/shared/theme'
import { useBook, useBookLove } from '../api/hooks'
import type { BookDetail } from '../api/types'
import { BookAuthors } from '../components/BookAuthors'
import { BookContents } from '../components/BookContents'
import { readLabel } from '../hooks/use-book-actions'
import { orderOf } from '../lib/book-order'
import { bookPlaceRoute, BOOKS_ROUTE, readBookRoute } from '../lib/book-routes'
import { bookProblem, isRead, progressText, wayOut } from '../lib/book-state'

const Cover = styled(PrintedCover)`
  flex-shrink: 0;
  width: 2.5rem;
  border-radius: var(--radius-sm);
`

const Head = styled(ItemHeader)`
  > button { ${touchSize} }
`

const Buttons = styled(HeaderActions)`
  > :is(a, button) { ${touchSize} }
`

const Contents = styled.div`
  flex: 1;
  max-width: 60rem;
  min-height: 0;
  padding: 0 var(--space-sm);
`

const Notice = styled.div`
  padding: 0 var(--space-lg);
`

function OpenedBook({ book }: { book: BookDetail }) {
  const { publicId, title, language, authors, chapters, reading } = book
  useDocumentTitle(title)
  const navigate = useNavigate()
  const showDetails = useContextPanelStore(state => state.setSelectedItem)
  const love = useBookLove(book)
  const isAdmin = useIsAdmin()
  const problem = bookProblem(book.state)
  const fact = problem ?? (isRead(book) ? 'Read' : progressText(book))
  const current = reading.place && orderOf(book).chapterAt(reading.place)

  return (
    <>
      <Head>
        <BackButton home={BOOKS_ROUTE} />
        <Cover source={book.coverUrl} />
        <Names>
          <Title text={title} language={language} textRole="title" element="h1" />
          <span><BookAuthors authors={authors} /></span>
          {fact && <Fact>{fact}</Fact>}
        </Names>
        <Buttons>
          <FavoriteButton size="sm" love={love} />
          <Button variant="ghost" size="sm" onClick={() => showDetails({ type: 'book', publicId })}>Details</Button>
          {!problem && (
            <Button asChild>
              <ReadLink to={readBookRoute(publicId)}>{readLabel(book)}</ReadLink>
            </Button>
          )}
        </Buttons>
      </Head>
      {chapters.length > 0 && !problem ? (
        <Contents>
          <BookContents
            book={book}
            current={current}
            onChoose={({ place }) => { if (place) navigate(bookPlaceRoute(publicId, { place })) }}
          />
        </Contents>
      ) : (
        <Notice>
          <PageMessage>
            {problem ? `This book cannot be opened. ${wayOut(book.state, isAdmin)}`.trim() : 'This book has no list of its chapters.'}
          </PageMessage>
        </Notice>
      )}
    </>
  )
}

/** A book with its chapters. What else is known of it stands in the details beside the page. */
export function BookDetailPage() {
  const { bookId = '' } = useParams<{ bookId: string }>()
  const book = useBook(bookId)
  useDetailsBeside('book', bookId)

  if (isGone(book.error)) {
    return (
      <Page>
        <PageMessage role="alert">This book is no longer in your libraries.</PageMessage>
        <TextLink to={BOOKS_ROUTE}>All books</TextLink>
      </Page>
    )
  }

  return (
    <ItemLayout>
      {book.data && <OpenedBook key={bookId} book={book.data.data} />}
      {book.isPending && <LoadingItem label="Loading book" />}
      {book.isLoadingError && (
        <Page><RetryNotice message="The book could not be loaded." retry={book.refetch} /></Page>
      )}
    </ItemLayout>
  )
}
