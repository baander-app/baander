import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { PageMessage, Section, TextLink } from '@/shared/components/page-layout'
import { ContentText } from '@/shared/typography'
import { useBookAuthors, useBooks, useBookSeries } from '../../api/hooks'
import { bookAuthorRoute, bookSeriesRoute, booksNamedRoute, passageSearchRoute } from '../../lib/book-routes'
import { BookCard } from '../BookCard'
import { BookGroupCard } from '../BookGroupCard'
import { BookShelf } from '../BookShelf'

const SHOWN = 12

/** The books, their authors and series that the general search finds by name. */
export function BookSearchResults({ query }: { query: string }) {
  const books = useBooks({ q: query, limit: SHOWN })
  const authors = useBookAuthors({ q: query, limit: SHOWN })
  const series = useBookSeries({ q: query, limit: SHOWN })

  if (books.isPending || authors.isPending || series.isPending) return <LoadingCards label="Searching books" />
  if (books.isLoadingError || authors.isLoadingError || series.isLoadingError) {
    const retry = () => Promise.all([books.refetch(), authors.refetch(), series.refetch()])
    return <RetryNotice message="Books could not be searched." retry={retry} />
  }
  const inside = <TextLink to={passageSearchRoute(query)}>Search inside the books</TextLink>
  const groups = [
    { id: 'found-book-authors', title: 'Authors of books', found: authors.data.data, routeOf: bookAuthorRoute },
    { id: 'found-book-series', title: 'Series of books', found: series.data.data, routeOf: bookSeriesRoute },
  ].filter(({ found }) => found.length > 0)

  if (books.data.data.length === 0 && groups.length === 0) {
    return (
      <Section aria-label="Books">
        <PageMessage role="status">No books for “<ContentText text={query} textRole="body" />”.</PageMessage>
        {inside}
      </Section>
    )
  }

  return (
    <>
      {books.data.data.length > 0 && (
        <BookShelf id="found-books" title="Books" all={{ label: 'All matching books', route: booksNamedRoute(query) }}>
          <CardGrid>{books.data.data.map(book => <BookCard key={book.publicId} book={book} />)}</CardGrid>
        </BookShelf>
      )}
      {groups.map(({ id, title, found, routeOf }) => (
        <BookShelf key={id} id={id} title={title}>
          <CardGrid>
            {found.map(group => <BookGroupCard key={group.name} group={group} route={routeOf(group.name)} />)}
          </CardGrid>
        </BookShelf>
      ))}
      {inside}
    </>
  )
}
