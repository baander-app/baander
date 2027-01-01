import { ChevronRight, ChevronLeft } from 'lucide-react'
import styled from 'styled-components'
import { BackOffer } from '@/features/reader/components/BackOffer'
import { Offer, WayRow, WayRows } from '@/features/reader/components/way-on-styles'
import { textRole } from '@/shared/theme'
import type { ReactNode } from 'react'
import type { IssueDetail, NeighbourIssue } from '../../api/types'
import { IssueName } from '../IssueName'

const StripCard = styled.div`
  justify-self: end;
  border: 1px solid var(--color-border);
  border-radius: var(--radius-md);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
  pointer-events: auto;

  [data-rested] & { pointer-events: none; }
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
  /** The page before the last jump, or null where the lower bar leads back to it. */
  returnPage: number | null
  /** The issue before, offered on the first page. */
  previous: NeighbourIssue | null
  /** The next newer issue, offered on the last page. */
  next: NeighbourIssue | null
  rightToLeft: boolean
  /** What leads through the finds, where the lower bar has no room for it. */
  strip: ReactNode
  onGoBack: () => void
  onOpenIssue: (issueId: string) => void
}

/** The ways out of the shown page that turning does not have. The chevrons point the way that the pages go. */
export function WayOn({ issue, returnPage, previous, next, rightToLeft, strip, onGoBack, onOpenIssue }: WayOnProps) {
  const offers = [
    { label: 'Previous issue', neighbour: previous, isToTheLeft: !rightToLeft },
    { label: 'Next issue', neighbour: next, isToTheLeft: rightToLeft },
  ]

  return (
    <WayRows>
      <WayRow>
        {returnPage !== null && <BackOffer to={`page ${returnPage}`} onGoBack={onGoBack} />}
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
      </WayRow>
      {strip && <StripCard>{strip}</StripCard>}
    </WayRows>
  )
}
