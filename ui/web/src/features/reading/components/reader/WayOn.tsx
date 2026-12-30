import { ChevronRight, ChevronLeft, Undo2 } from 'lucide-react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import type { IssueDetail, NeighbourIssue } from '../../api/types'
import { issueLabel } from '../../lib/issue-label'

const Row = styled.div`
  position: absolute;
  right: var(--space-md);
  bottom: calc(var(--lower-bar) + var(--space-sm));
  left: var(--space-md);
  display: flex;
  align-items: flex-end;
  gap: var(--space-sm);
  pointer-events: none;
  transition: opacity 120ms ease-out;

  @media (max-width: 767px) {
    right: var(--space-sm);
    left: var(--space-sm);
  }
`

const Offer = styled(Button)`
  min-width: 0;
  height: auto;
  min-height: 2.25rem;
  flex-shrink: 1;
  padding: var(--space-xs) var(--space-sm);
  border-color: var(--color-border);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
  pointer-events: auto;

  &:hover { background-color: var(--color-hover); }
  &:active { background-color: var(--color-pressed); }

  [data-rested] & { pointer-events: none; }

  @media (pointer: coarse) { min-height: 2.75rem; }
`

const AtEnd = styled.div`
  display: flex;
  min-width: 0;
  gap: var(--space-sm);
  margin-inline-start: auto;
`

const Names = styled.span`
  display: grid;
  min-width: 0;
  text-align: start;
`

const IssueName = styled.span`
  ${textRole('caption')}
  overflow: hidden;
  color: var(--color-muted-foreground);
  text-overflow: ellipsis;

  button:is(:hover, :active) & { color: var(--color-state-muted-foreground); }
`

interface WayOnProps {
  issue: IssueDetail
  /** The page before the last jump. */
  returnPage: number | null
  /** The issue before, offered on the first page. */
  previous: NeighbourIssue | null
  /** The next newer issue, offered on the last page. */
  next: NeighbourIssue | null
  onGoBack: () => void
  onOpenIssue: (issueId: string) => void
}

/** The ways out of the shown page that turning does not have. */
export function WayOn({ issue, returnPage, previous, next, onGoBack, onOpenIssue }: WayOnProps) {
  const nameOf = ({ designation }: NeighbourIssue) => issueLabel({ publication: issue.publication, designation }).name

  return (
    <Row>
      {returnPage !== null && (
        <Offer variant="ghost" onClick={onGoBack}>
          <Undo2 />
          Back to page {returnPage}
        </Offer>
      )}
      <AtEnd>
        {previous && (
          <Offer variant="ghost" onClick={() => onOpenIssue(previous.publicId)}>
            <ChevronLeft />
            <Names>
              Previous issue{' '}
              <IssueName>{nameOf(previous)}</IssueName>
            </Names>
          </Offer>
        )}
        {next && (
          <Offer variant="ghost" onClick={() => onOpenIssue(next.publicId)}>
            <Names>
              Next issue{' '}
              <IssueName>{nameOf(next)}</IssueName>
            </Names>
            <ChevronRight />
          </Offer>
        )}
      </AtEnd>
    </Row>
  )
}
