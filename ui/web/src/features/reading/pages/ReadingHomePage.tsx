import { useSearchParams } from 'react-router-dom'
import { useBooks } from '@/features/books/api/hooks'
import { BookCard } from '@/features/books/components/BookCard'
import { BookShelf } from '@/features/books/components/BookShelf'
import { PassageSearchResults } from '@/features/books/components/search/PassageSearchResults'
import { BOOKS_ROUTE } from '@/features/books/lib/book-routes'
import { MAX_QUERY_LENGTH } from '@/features/reader/lib/search-words'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageHeader, PageMessage, PageTitle, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { SearchForm } from '@/shared/components/search-form'
import { useFreshPageSearch, usePublications } from '../api/hooks'
import { ContinueReading } from '../components/ContinueReading'
import { PublicationCard } from '../components/PublicationCard'
import { PageSearchResults } from '../components/search/PageSearchResults'
import { useReadingKinds } from '../hooks/use-reading-kinds'
import { PUBLICATIONS_ROUTE } from '../lib/reading-routes'

const TITLES = { page: 1, limit: 24, sort: 'loved_desc' } as const
const LAST_BOOKS = { page: 1, limit: 12, sort: 'added_desc' } as const

function Titles() {
  const { data, isPending, isLoadingError, refetch } = usePublications(TITLES)

  if (isPending) return <LoadingCards label="Loading titles" />
  if (isLoadingError) return <RetryNotice message="Titles could not be loaded." retry={refetch} />
  if (data.data.length === 0) {
    return <PageMessage>No magazines, newspapers or comics yet. They appear here after a library scan.</PageMessage>
  }

  return (
    <CardGrid>
      {data.data.map(publication => <PublicationCard key={publication.publicId} publication={publication} />)}
    </CardGrid>
  )
}

function LastBooks() {
  const { data, isPending, isLoadingError, refetch } = useBooks(LAST_BOOKS)

  if (isPending) return <LoadingCards label="Loading books" />
  if (isLoadingError) return <RetryNotice message="Books could not be loaded." retry={refetch} />
  if (data.data.length === 0) return <PageMessage>No books yet. They appear here after a library scan.</PageMessage>

  return <CardGrid>{data.data.map(book => <BookCard key={book.publicId} book={book} />)}</CardGrid>
}

function Shelves() {
  const { issues, books } = useReadingKinds()

  return (
    <>
      <Section aria-labelledby="continue-reading">
        <SectionTitle id="continue-reading">Continue Reading</SectionTitle>
        <ContinueReading />
      </Section>
      {books && (
        <BookShelf id="last-books" title="Recently added books" all={{ label: 'All books', route: BOOKS_ROUTE }}>
          <LastBooks />
        </BookShelf>
      )}
      {issues && (
        <Section aria-labelledby="reading-titles">
          <PageHeader>
            <SectionTitle id="reading-titles">Titles</SectionTitle>
            <TextLink to={PUBLICATIONS_ROUTE}>All titles</TextLink>
          </PageHeader>
          <Titles />
        </Section>
      )}
    </>
  )
}

/** What was found in the text of issues, and in that of books. With both, each has its heading. */
function Found({ query }: { query: string }) {
  const { issues, books } = useReadingKinds()
  if (!books) return <PageSearchResults query={query} />
  if (!issues) return <PassageSearchResults query={query} />

  return (
    <>
      <BookShelf id="found-in-books" title="Books"><PassageSearchResults query={query} /></BookShelf>
      <BookShelf id="found-in-issues" title="Issues"><PageSearchResults query={query} /></BookShelf>
    </>
  )
}

/** The words that are searched stand in the address, so that Back returns to them from the reader. */
export function ReadingHomePage() {
  const [params, setParams] = useSearchParams()
  const { books } = useReadingKinds()
  const query = params.get('q') ?? ''
  const askAfresh = useFreshPageSearch()
  const search = (words: string) => {
    if (words !== '') askAfresh(words)
    setParams(words === '' ? {} : { q: words })
  }

  return (
    <Page>
      <PageHeader>
        <PageTitle>Reading</PageTitle>
        <SearchForm
          label={books ? 'Search the pages of all issues and books' : 'Search the pages of all issues'}
          field="Words on the pages"
          query={query}
          maxLength={MAX_QUERY_LENGTH}
          onSearch={search}
        />
      </PageHeader>
      {query === '' ? <Shelves /> : <Found query={query} />}
    </Page>
  )
}
