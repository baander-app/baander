import { BookSearchResults } from '@/features/books/components/search/BookSearchResults'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { PageHeader, PageMessage, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { ContentText } from '@/shared/typography'
import { useIssuesNamed, usePublications } from '../../api/hooks'
import { useReadingKinds } from '../../hooks/use-reading-kinds'
import { pageSearchRoute, publicationsNamedRoute } from '../../lib/reading-routes'
import { IssueCard } from '../IssueCard'
import { PublicationCard } from '../PublicationCard'

const SHOWN = 12

/** The titles and issues that the search finds by name. */
function IssueSearchResults({ query }: { query: string }) {
  const titles = usePublications({ q: query, limit: SHOWN })
  const issues = useIssuesNamed({ q: query, limit: SHOWN })

  if (titles.isPending || issues.isPending) return <LoadingCards label="Searching titles and issues" />
  if (titles.isLoadingError || issues.isLoadingError) {
    const retry = () => Promise.all([titles.refetch(), issues.refetch()])
    return <RetryNotice message="Titles and issues could not be searched." retry={retry} />
  }
  const onPages = <TextLink to={pageSearchRoute(query)}>Search inside the issues</TextLink>

  if (titles.data.data.length === 0 && issues.data.data.length === 0) {
    return (
      <Section aria-label="Reading">
        <PageMessage role="status">
          No titles or issues for “<ContentText text={query} textRole="body" />”.
        </PageMessage>
        {onPages}
      </Section>
    )
  }

  return (
    <>
      {titles.data.data.length > 0 && (
        <Section aria-labelledby="found-titles">
          <PageHeader>
            <SectionTitle id="found-titles">Titles</SectionTitle>
            <TextLink to={publicationsNamedRoute(query)}>All matching titles</TextLink>
          </PageHeader>
          <CardGrid>
            {titles.data.data.map(title => <PublicationCard key={title.publicId} publication={title} />)}
          </CardGrid>
        </Section>
      )}
      <Section aria-labelledby="found-issues">
        <PageHeader>
          <SectionTitle id="found-issues">Issues</SectionTitle>
          {onPages}
        </PageHeader>
        {issues.data.data.length === 0 && (
          <PageMessage>Add a date, a week, a number or the name of a story to find an issue.</PageMessage>
        )}
        <CardGrid>
          {issues.data.data.map(issue => <IssueCard key={issue.publicId} issue={issue} namesTitle />)}
        </CardGrid>
      </Section>
    </>
  )
}

/** The titles, issues and books that the general search finds by name. */
export function ReadingSearchResults({ query }: { query: string }) {
  const { issues, books } = useReadingKinds()

  return (
    <>
      {books && <BookSearchResults query={query} />}
      {issues && <IssueSearchResults query={query} />}
    </>
  )
}
