import styled from 'styled-components'
import {
  Found,
  FoundCover,
  FoundItem,
  FoundItems,
  FoundLink,
  FoundList,
  FoundNames,
  LoadingFound,
} from '@/features/reader/components/found-styles'
import { MatchLine } from '@/features/reader/components/MatchLine'
import { PlaceName } from '@/features/reader/components/place-entry'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardLine, CardLink } from '@/shared/components/media-cards'
import { PageMessage } from '@/shared/components/page-layout'
import { ContentText } from '@/shared/typography'
import { usePageSearch } from '../../api/hooks'
import type { MatchingIssue } from '../../api/types'
import { issueFullName, issueLabel } from '../../lib/issue-label'
import { issuePageRoute, issueRoute } from '../../lib/reading-routes'
import { foundPagesText } from '../../lib/search-text'

const PageLink = styled(FoundLink)`
  @media (min-width: 768px) {
    grid-template-columns: 4.5rem minmax(0, 1fr);
    gap: var(--space-sm);
    align-items: baseline;
  }
`

function FoundIssue({ issue, pages, query }: MatchingIssue & { query: string }) {
  const { title, language } = issue.publication
  const { name, caption } = issueLabel(issue)
  const facts = [name === title ? null : name, caption].filter(fact => fact !== null)

  return (
    <FoundItem aria-label={issueFullName(issue)}>
      <FoundCover source={issue.coverUrl} />
      <Found>
        <FoundNames>
          <CardLink to={issueRoute(issue.publicId)}>
            <ContentText text={title} textRole="body" />
          </CardLink>
          {facts.length > 0 && <CardLine>{facts.join(' · ')}</CardLine>}
        </FoundNames>
        <FoundList>
          {pages.map(({ page, line }) => (
            <li key={page}>
              <PageLink to={issuePageRoute(issue.publicId, { page, words: query })}>
                <PlaceName>Page {page}</PlaceName>
                <MatchLine line={line} language={language} />
              </PageLink>
            </li>
          ))}
        </FoundList>
      </Found>
    </FoundItem>
  )
}

/** The pages of all issues that hold the words, under their issues. A page opens in the reader. */
export function PageSearchResults({ query }: { query: string }) {
  const { data, isPending, isLoadingError, refetch } = usePageSearch(query)

  if (isPending) {
    return (
      <FoundItems role="status" aria-label="Searching the pages">
        {[0, 1, 2].map(index => <LoadingFound key={index} />)}
      </FoundItems>
    )
  }
  if (isLoadingError) return <RetryNotice message="The pages could not be searched." retry={refetch} />
  if (data.issues.length === 0) {
    return (
      <PageMessage role="status">
        No page has these words. Scanned pages are found once the server has read them, and comics are not searched.
      </PageMessage>
    )
  }
  const shown = data.issues.reduce((sum, { pages }) => sum + pages.length, 0)

  return (
    <FoundItems>
      <PageMessage role="status">{foundPagesText(data.total, shown, data.issues.length)}</PageMessage>
      {data.issues.map(found => <FoundIssue key={found.issue.publicId} query={query} {...found} />)}
    </FoundItems>
  )
}
