import { ChevronLeft } from 'lucide-react'
import { Link, Navigate, useParams } from 'react-router-dom'
import styled from 'styled-components'
import { isGone } from '@/shared/api-client/answers'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageMessage, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { usePublication, usePublicationIssues } from '../api/hooks'
import type { Publication } from '../api/types'
import { IssueCard } from '../components/IssueCard'
import { issueCountText } from '../lib/issue-state'
import { issuesByYear } from '../lib/issue-years'
import { PUBLICATIONS_ROUTE } from '../lib/reading-routes'

const ISSUES_PER_PAGE = 50

const Header = styled.header`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;
`

/** One line where the counts fit beside the title; on a phone they go below it. */
const Names = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: baseline;
  column-gap: var(--space-md);
  min-width: 0;
`

const Title = styled(ContentText)`
  min-width: 0;
  margin: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

const Counts = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  font-variant-numeric: tabular-nums;
`

function counts({ issueCount, unreadCount }: Publication): string {
  return unreadCount > 0 ? `${issueCountText(issueCount)}, ${unreadCount} unread` : issueCountText(issueCount)
}

function Issues({ publicationId }: { publicationId: string }) {
  const { page, changePage, beyond } = usePageParam()
  const issues = usePublicationIssues(publicationId, { page, limit: ISSUES_PER_PAGE })

  if (issues.isPending) return <LoadingCards label="Loading issues" />
  if (issues.isLoadingError) return <RetryNotice message="Issues could not be loaded." retry={issues.refetch} />
  const outside = beyond(issues.data.meta)
  if (outside) return <Navigate to={outside} replace />
  if (issues.data.data.length === 0) return <PageMessage>This title has no issues.</PageMessage>
  const years = issuesByYear(issues.data.data)

  return (
    <>
      {years.map(({ year, issues: ofYear }) => (
        <Section key={year ?? 'none'} aria-label={year === null ? 'Issues without a year' : String(year)}>
          {(year !== null || years.length > 1) && <SectionTitle>{year ?? 'Without a year'}</SectionTitle>}
          <CardGrid>
            {ofYear.map(issue => <IssueCard key={issue.publicId} issue={issue} />)}
          </CardGrid>
        </Section>
      ))}
      <Pager label="Pages of issues" meta={issues.data.meta} onPage={changePage} />
    </>
  )
}

export function PublicationPage() {
  const { publicationId = '' } = useParams<{ publicationId: string }>()
  const publication = usePublication(publicationId)

  if (isGone(publication.error)) {
    return (
      <Page>
        <PageMessage role="alert">This title is no longer in your libraries.</PageMessage>
        <TextLink to={PUBLICATIONS_ROUTE}>All titles</TextLink>
      </Page>
    )
  }

  return (
    <Page>
      <Header>
        <Button asChild variant="ghost" size="icon">
          <Link to={PUBLICATIONS_ROUTE} aria-label="All titles">
            <ChevronLeft size={16} aria-hidden="true" />
          </Link>
        </Button>
        {publication.data ? (
          <Names>
            <Title text={publication.data.data.title} textRole="title" element="h1" />
            <Counts>{counts(publication.data.data)}</Counts>
          </Names>
        ) : publication.isPending ? <Skeleton style={{ width: '14rem', height: '1.875rem' }} /> : null}
      </Header>
      {publication.isLoadingError
        ? <RetryNotice message="This title could not be loaded." retry={publication.refetch} />
        : <Issues key={publicationId} publicationId={publicationId} />}
    </Page>
  )
}
