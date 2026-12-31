import { useRef } from 'react'
import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { PrintedCover } from '@/features/reader/components/PrintedCover'
import { ReadMark } from '@/features/reader/components/ReadMark'
import { isGone } from '@/shared/api-client/answers'
import { RetryNotice } from '@/shared/components/load-notices'
import { PageMessage, TextLink } from '@/shared/components/page-layout'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import { ContentText } from '@/shared/typography'
import { useDownloadIssue, useIssue } from '../api/hooks'
import type { IssueDetail } from '../api/types'
import { useReadMarkActions } from '../hooks/use-issue-actions'
import { useIssueCorrections } from '../hooks/use-issue-corrections'
import { ISSUE_CORRECTIONS } from '../lib/issue-corrections'
import { issueLabel } from '../lib/issue-label'
import { isRead, issueProblem, readingProgress } from '../lib/issue-state'
import { issueRoute, publicationRoute } from '../lib/reading-routes'
import { IssueCorrectionDialog } from './corrections/IssueCorrectionDialog'
import { IssueCopies } from './IssueCopies'
import { IssueCaption, IssueName } from './IssueName'

const Panel = styled.div`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
  padding-bottom: var(--space-md);
`

const Cover = styled(PrintedCover)`
  height: 18rem;
  aspect-ratio: auto;
  border-radius: var(--radius-lg);
`

const Names = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
  overflow-wrap: anywhere;

  h2, p {
    margin: 0;
  }
`

const Name = styled.p`
  ${textRole('subtitle')}
`

const Facts = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

const Actions = styled.div`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-sm);
`

const OpenLink = styled(Link)`
  text-decoration: none;
`

const Administration = styled.section`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
  border-top: 1px solid var(--color-border);
  padding-top: var(--space-md);
`

const AdministrationTitle = styled.h3`
  ${textRole('body')}
  margin: 0;
  font-weight: 600;
`

function IssueDetails({ issue }: { issue: IssueDetail }) {
  const { publication, pageCount, copies } = issue
  const heading = useRef<HTMLHeadingElement>(null)
  const marks = useReadMarkActions(issue)
  const download = useDownloadIssue()
  const corrections = useIssueCorrections(heading)
  const { name, caption } = issueLabel(issue)
  const progress = readingProgress(issue)
  const problem = issueProblem(issue.state)
  const facts = [pageCount === null ? null : `${pageCount} pages`, progress].filter(fact => fact !== null)

  return (
    <Panel>
      <Cover source={issue.coverUrl} />
      <Names>
        <ContentText text={publication.title} textRole="title" element="h2" />
        {name !== publication.title && <Name><IssueName issue={issue} textRole="subtitle" /></Name>}
        {(caption !== null || facts.length > 0) && (
          <Facts>
            <IssueCaption issue={issue} textRole="caption" />
            {caption !== null && facts.length > 0 && ' · '}
            {facts.join(' · ')}
          </Facts>
        )}
        {problem && <Facts>{problem}</Facts>}
        {isRead(issue) && <ReadMark />}
      </Names>
      <Actions>
        <Button asChild>
          <OpenLink to={issueRoute(issue.publicId)}>{progress ? 'Continue' : 'Open'}</OpenLink>
        </Button>
        {marks.map(({ label, run, disabled }) => (
          <Button key={label} variant="outline" disabled={disabled} onClick={run}>{label}</Button>
        ))}
        {issue.canDownload && (
          <Button variant="outline" disabled={download.isPending} onClick={() => download.mutate(issue)}>
            {download.isPending ? 'Downloading…' : 'Download'}
          </Button>
        )}
      </Actions>
      <TextLink to={publicationRoute(publication.publicId)}>All issues of this title</TextLink>
      {copies && (
        <Administration aria-labelledby="issue-copies">
          <AdministrationTitle id="issue-copies" ref={heading} tabIndex={-1}>
            {copies.length === 1 ? 'File' : 'Copies'}
          </AdministrationTitle>
          <IssueCopies
            copies={copies}
            onSeparate={(copy, control) => corrections.start({ kind: 'separate', issue, copy }, control)}
          />
          <Actions>
            {ISSUE_CORRECTIONS.map(({ kind, label }) => (
              <Button
                key={kind}
                variant="outline"
                size="sm"
                onClick={event => corrections.start({ kind, issue }, event.currentTarget)}
              >
                {label}
              </Button>
            ))}
          </Actions>
        </Administration>
      )}
      <IssueCorrectionDialog corrections={corrections} />
    </Panel>
  )
}

export function IssueDetailsPanel({ issueId }: { issueId: string }) {
  const issue = useIssue(issueId)

  if (isGone(issue.error)) return <PageMessage role="status">This issue is no longer in your libraries.</PageMessage>
  if (issue.isLoadingError) return <RetryNotice message="The issue could not be loaded." retry={issue.refetch} />
  if (!issue.data) return <PageMessage role="status">Loading issue…</PageMessage>

  return <IssueDetails key={issueId} issue={issue.data.data} />
}
