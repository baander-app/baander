import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { RetryNotice } from '@/shared/components/load-notices'
import { CardLine, CardLink } from '@/shared/components/media-cards'
import { PageMessage } from '@/shared/components/page-layout'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { focusVisibleRing, textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { usePageSearch } from '../../api/hooks'
import type { MatchingIssue } from '../../api/types'
import { issueFullName, issueLabel } from '../../lib/issue-label'
import { issuePageRoute, issueRoute } from '../../lib/reading-routes'
import { foundPagesText } from '../../lib/search-text'
import { IssueCover } from '../IssueCover'
import { Line } from './line-style'
import { MatchLine } from './MatchLine'

const Results = styled.div`
  display: grid;
  gap: var(--space-md);
  max-width: 60rem;
`

const Issue = styled.article`
  display: grid;
  grid-template-columns: 5rem minmax(0, 1fr);
  gap: var(--space-md);
  padding: var(--space-md);
  border-radius: var(--radius-lg);
  background-color: var(--color-card);

  @media (max-width: 767px) { grid-template-columns: 3.5rem minmax(0, 1fr); }
`

const Cover = styled(IssueCover)`
  border-radius: var(--radius-sm);
`

const Found = styled.div`
  display: grid;
  align-content: start;
  gap: var(--space-sm);
  min-width: 0;
`

const Names = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
`

const Pages = styled.ul`
  display: grid;
  gap: 2px;
  margin: 0 calc(-1 * var(--space-sm));
  padding: 0;
  list-style: none;
`

const PageLink = styled(Link)`
  display: grid;
  grid-template-columns: 4.5rem minmax(0, 1fr);
  gap: var(--space-sm);
  align-items: baseline;
  padding: var(--space-xs) var(--space-sm);
  border-radius: var(--radius-md);
  color: var(--color-foreground);
  text-decoration: none;
  ${focusVisibleRing}

  &:hover { background-color: var(--color-hover); }
  &:hover ${Line} { color: var(--color-state-muted-foreground); }

  @media (max-width: 767px) { grid-template-columns: minmax(0, 1fr); gap: 0; }
  @media (pointer: coarse) { min-height: 2.75rem; align-content: center; }
`

const PageNumber = styled.span`
  ${textRole('mono-sm')}
`

const LoadingIssue = styled(Skeleton)`
  width: 100%;
  height: 9rem;
  border-radius: var(--radius-lg);
`

function FoundIssue({ issue, pages, query }: MatchingIssue & { query: string }) {
  const { title } = issue.publication
  const { name, caption } = issueLabel(issue)
  const facts = [name === title ? null : name, caption].filter(fact => fact !== null)

  return (
    <Issue aria-label={issueFullName(issue)}>
      <Cover source={issue.coverUrl} />
      <Found>
        <Names>
          <CardLink to={issueRoute(issue.publicId)}>
            <ContentText text={title} textRole="body" />
          </CardLink>
          {facts.length > 0 && <CardLine>{facts.join(' · ')}</CardLine>}
        </Names>
        <Pages>
          {pages.map(({ page, line }) => (
            <li key={page}>
              <PageLink to={issuePageRoute(issue.publicId, { page, words: query })}>
                <PageNumber>Page {page}</PageNumber>
                <MatchLine line={line} />
              </PageLink>
            </li>
          ))}
        </Pages>
      </Found>
    </Issue>
  )
}

/** The pages of all issues that hold the words, under their issues. A page opens in the reader. */
export function PageSearchResults({ query }: { query: string }) {
  const { data, isPending, isLoadingError, refetch } = usePageSearch(query)

  if (isPending) {
    return (
      <Results role="status" aria-label="Searching the pages">
        {[0, 1, 2].map(index => <LoadingIssue key={index} />)}
      </Results>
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
    <Results>
      <PageMessage role="status">{foundPagesText(data.total, shown, data.issues.length)}</PageMessage>
      {data.issues.map(found => <FoundIssue key={found.issue.publicId} query={query} {...found} />)}
    </Results>
  )
}
