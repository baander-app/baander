import { ChevronRight, ChevronLeft, Undo2 } from 'lucide-react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import type { IssueDetail, NeighbourIssue } from '../../api/types'
import { IssueName } from '../IssueName'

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

const Name = styled.span`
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
  rightToLeft: boolean
  onGoBack: () => void
  onOpenIssue: (issueId: string) => void
}

/** The ways out of the shown page that turning does not have. The chevrons point the way that the pages go. */
export function WayOn({ issue, returnPage, previous, next, rightToLeft, onGoBack, onOpenIssue }: WayOnProps) {
  const offers = [
    { label: 'Previous issue', neighbour: previous, isToTheLeft: !rightToLeft },
    { label: 'Next issue', neighbour: next, isToTheLeft: rightToLeft },
  ]

  return (
    <Row>
      {returnPage !== null && (
        <Offer variant="ghost" onClick={onGoBack}>
          <Undo2 />
          Back to page {returnPage}
        </Offer>
      )}
      <AtEnd>
        {offers.map(({ label, neighbour, isToTheLeft }) => neighbour && (
          <Offer key={label} variant="ghost" onClick={() => onOpenIssue(neighbour.publicId)}>
            {isToTheLeft && <ChevronLeft />}
            <Names>
              {label}{' '}
              <Name>
                <IssueName issue={{ ...neighbour, publication: issue.publication }} textRole="caption" />
              </Name>
            </Names>
            {!isToTheLeft && <ChevronRight />}
          </Offer>
        ))}
      </AtEnd>
    </Row>
  )
}
