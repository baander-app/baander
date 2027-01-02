import { useRef, type RefObject } from 'react'
import { ChevronLeft } from 'lucide-react'
import { Link, Navigate, useParams } from 'react-router-dom'
import styled from 'styled-components'
import { FavoriteButton } from '@/features/catalog/components/FavoriteToggle'
import { ReadLink } from '@/features/reader/components/ReadLink'
import { useFocusAfterRemoval } from '@/features/reader/hooks/use-focus-after-removal'
import { isGone } from '@/shared/api-client/answers'
import { LoadingCards, RetryNotice } from '@/shared/components/load-notices'
import { CardGrid } from '@/shared/components/media-cards'
import { Page, PageMessage, Section, SectionTitle, TextLink } from '@/shared/components/page-layout'
import { Pager } from '@/shared/components/pager'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { SortSelect } from '@/shared/components/ui/sort-select'
import { pageHeading } from '@/shared/hooks/use-corrections'
import { useDocumentTitle } from '@/shared/hooks/use-document-title'
import { usePageParam } from '@/shared/hooks/use-page-param'
import { textRole, touchSize } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useContinueReading, usePublication, usePublicationIssues, usePublicationLove } from '../api/hooks'
import type { IssueSummary, Publication } from '../api/types'
import { IssueCard } from '../components/IssueCard'
import { ISSUE_ORDERS, useIssueChoice } from '../hooks/use-issue-choice'
import { useReadAll } from '../hooks/use-read-all'
import { issueLabel } from '../lib/issue-label'
import { isBeingRead, issueCountText } from '../lib/issue-state'
import { issuesByYear } from '../lib/issue-years'
import { issueRoute, PUBLICATIONS_ROUTE } from '../lib/reading-routes'

const ISSUES_PER_PAGE = 50

const Header = styled.header`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  min-width: 0;

  > :is(a, button) { ${touchSize} }
`

/** One line where the counts fit beside the title; on a phone they go below it. */
const Names = styled.div`
  display: flex;
  flex: 1;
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

  /* Beside the two buttons a line has hardly room for a word. */
  @media (max-width: 767px) {
    overflow-wrap: anywhere;
    white-space: normal;
  }
`

const Counts = styled.span`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
  font-variant-numeric: tabular-nums;
`

const Tools = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);

  > a { ${touchSize} }
`

/** What the list of issues shows, always in one row. */
const Choices = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);

  > button { ${touchSize} }

  @media (max-width: 767px) {
    width: 100%;
    gap: var(--space-xs);

    > button { padding-inline: var(--space-sm); }
  }
`

const Years = styled.div`
  display: grid;
  gap: var(--space-xl);
  min-width: 0;
`

const NothingUnread = styled.div`
  display: grid;
  justify-items: start;
  gap: var(--space-md);

  > button { ${touchSize} }
`

function counts({ issueCount, unreadCount }: Publication): string {
  return unreadCount > 0 ? `${issueCountText(issueCount)}, ${unreadCount} unread` : issueCountText(issueCount)
}

function Favorite({ publication }: { publication: Publication }) {
  return <FavoriteButton size="sm" love={usePublicationLove(publication)} />
}

/** The server tells the issues that were read last, and one that lies behind these is not offered. */
const LAST_READ = { page: 1, limit: 100 }

function ContinueButton({ publicationId }: { publicationId: string }) {
  const { data } = useContinueReading(LAST_READ)
  const begun = data?.data.find(({ publication }) => publication.publicId === publicationId)
  if (!begun || !isBeingRead(begun.reading)) return null
  const { name } = issueLabel(begun)
  const page = `page ${begun.reading.page}`

  return (
    <Button asChild size="sm">
      <ReadLink to={issueRoute(begun.publicId)}>
        {name === begun.publication.title ? `Continue, ${page}` : `Continue ${name}, ${page}`}
      </ReadLink>
    </Button>
  )
}

function ReadAllButton({ publication }: { publication: Publication }) {
  const button = useRef<HTMLButtonElement>(null)
  const { hasUnread, ask, dialog } = useReadAll(publication, agreed => {
    const control = agreed ? pageHeading() : button.current
    control?.focus()
  })
  if (!hasUnread) return null

  return (
    <>
      <Button ref={button} variant="ghost" size="sm" onClick={ask}>Mark all as read</Button>
      {dialog}
    </>
  )
}

interface IssueListProps {
  issues: readonly IssueSummary[]
  unreadOnly: boolean
  onShowAll: () => void
}

/** An issue that is marked as read goes from the unread ones, and leaves the focus to the next. */
function IssueList({ issues, unreadOnly, onShowAll }: IssueListProps) {
  const list = useRef<HTMLDivElement>(null)
  useFocusAfterRemoval(issues.map(({ publicId }) => publicId), index => {
    const controls = [...list.current?.querySelectorAll('button') ?? []]
    const next = controls[index] ?? controls.at(-1)
    next?.focus()
  })
  const years = issuesByYear(issues)

  return (
    <Years ref={list}>
      {issues.length === 0 && (unreadOnly
        ? (
          <NothingUnread>
            <PageMessage role="status">You have read all issues of this title.</PageMessage>
            <Button variant="outline" onClick={onShowAll}>Show all issues</Button>
          </NothingUnread>
        )
        : <PageMessage>This title has no issues.</PageMessage>)}
      {years.map(({ year, issues: ofYear }) => (
        <Section key={year ?? 'none'} aria-label={year === null ? 'Issues without a year' : String(year)}>
          {(year !== null || years.length > 1) && <SectionTitle>{year ?? 'Without a year'}</SectionTitle>}
          <CardGrid>
            {ofYear.map(issue => <IssueCard key={issue.publicId} issue={issue} />)}
          </CardGrid>
        </Section>
      ))}
    </Years>
  )
}

interface IssuesProps {
  publicationId: string
  /** Undefined until the title is known. */
  kind: IssueSummary['kind'] | undefined
  /** Gets the focus from the button that ends the filter, and goes with it. */
  filter: RefObject<HTMLButtonElement | null>
}

function Issues({ publicationId, kind, filter }: IssuesProps) {
  const { page, changePage, beyond } = usePageParam()
  const { order, unreadOnly, asked, showUnreadOnly } = useIssueChoice(kind)
  const issues = usePublicationIssues(publicationId, { page, limit: ISSUES_PER_PAGE, ...asked })

  function showAll() {
    showUnreadOnly(false)
    filter.current?.focus()
  }

  // Those of a comic would come in the order of a magazine first.
  if (issues.isPending || kind === undefined) return <LoadingCards label="Loading issues" />
  if (issues.isLoadingError) return <RetryNotice message="Issues could not be loaded." retry={issues.refetch} />
  const outside = beyond(issues.data.meta)
  if (outside) return <Navigate to={outside} replace />

  return (
    <>
      <IssueList
        key={`${page} ${order} ${unreadOnly}`}
        issues={issues.data.data}
        unreadOnly={unreadOnly}
        onShowAll={showAll}
      />
      <Pager label="Pages of issues" meta={issues.data.meta} onPage={changePage} />
    </>
  )
}

export function PublicationPage() {
  const { publicationId = '' } = useParams<{ publicationId: string }>()
  const publication = usePublication(publicationId)
  const title = publication.data?.data
  useDocumentTitle(title?.title)
  const kind = title && (title.latestIssue?.kind ?? 'magazine')
  const { order, unreadOnly, chooseOrder, showUnreadOnly } = useIssueChoice(kind)
  const filter = useRef<HTMLButtonElement>(null)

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
        {title && (
          <>
            <Names>
              <Title text={title.title} textRole="title" element="h1" />
              <Counts>{counts(title)}</Counts>
            </Names>
            <Favorite publication={title} />
          </>
        )}
        {publication.isPending && <Skeleton style={{ width: '14rem', height: '1.875rem' }} />}
      </Header>
      {publication.isLoadingError
        ? <RetryNotice message="This title could not be loaded." retry={publication.refetch} />
        : (
          <>
            <Tools>
              {title && title.startedCount > 0 && <ContinueButton publicationId={publicationId} />}
              <Choices>
                <SortSelect options={ISSUE_ORDERS} value={order} onChange={chooseOrder} />
                <Button
                  ref={filter}
                  variant={unreadOnly ? 'secondary' : 'ghost'}
                  size="sm"
                  aria-pressed={unreadOnly}
                  onClick={() => showUnreadOnly(!unreadOnly)}
                >
                  Unread
                </Button>
                {title && <ReadAllButton key={publicationId} publication={title} />}
              </Choices>
            </Tools>
            <Issues key={publicationId} publicationId={publicationId} kind={kind} filter={filter} />
          </>
        )}
    </Page>
  )
}
