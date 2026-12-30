import { LoadingCovers } from '@/features/spoken-audio/components/LoadingCovers'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { PageHeader, PageMessage, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { ContentText } from '@/shared/typography'
import { useAudiobooks, useAuthors, useBookSeries } from '../../api/hooks'
import { authorRoute, booksNamedRoute, seriesRoute } from '../../lib/audiobook-routes'
import { BookCard } from '../BookCard'
import { BookGroupCard } from '../BookGroupCard'

const SHOWN = 12

/** The audiobooks, authors and series that the general search finds. */
export function AudiobookSearchResults({ query }: { query: string }) {
  const books = useAudiobooks({ q: query, limit: SHOWN })
  const authors = useAuthors({ q: query, limit: SHOWN })
  const series = useBookSeries({ q: query, limit: SHOWN })

  if (books.isPending || authors.isPending || series.isPending) return <LoadingCovers label="Searching audiobooks" />
  if (books.isLoadingError || authors.isLoadingError || series.isLoadingError) {
    const retry = () => Promise.all([books.refetch(), authors.refetch(), series.refetch()])
    return <RetryNotice message="Audiobooks could not be searched." retry={retry} />
  }
  const groups = [
    { id: 'found-authors', title: 'Authors', found: authors.data.data, routeOf: authorRoute },
    { id: 'found-series', title: 'Audiobook series', found: series.data.data, routeOf: seriesRoute },
  ].filter(({ found }) => found.length > 0)

  if (books.data.data.length === 0 && groups.length === 0) {
    return (
      <Section aria-label="Audiobooks">
        <PageMessage role="status">No audiobooks for “<ContentText text={query} textRole="body" />”.</PageMessage>
      </Section>
    )
  }

  return (
    <>
      {books.data.data.length > 0 && (
        <Section aria-labelledby="found-audiobooks">
          <PageHeader>
            <SectionTitle id="found-audiobooks">Audiobooks</SectionTitle>
            <TextLink to={booksNamedRoute(query)}>All matching audiobooks</TextLink>
          </PageHeader>
          <CardGrid>{books.data.data.map(book => <BookCard key={book.publicId} book={book} />)}</CardGrid>
        </Section>
      )}
      {groups.map(({ id, title, found, routeOf }) => (
        <Section key={id} aria-labelledby={id}>
          <SectionTitle id={id}>{title}</SectionTitle>
          <CardGrid>
            {found.map(group => <BookGroupCard key={group.name} group={group} route={routeOf(group.name)} />)}
          </CardGrid>
        </Section>
      ))}
    </>
  )
}
