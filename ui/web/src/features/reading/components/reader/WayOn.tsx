import { ChevronRight, ChevronLeft } from 'lucide-react'
import styled from 'styled-components'
import { BackOffer } from '@/features/reader/components/BackOffer'
import { STAYS } from '@/features/reader/components/reader-frame'
import { Offer, OfferedName, OfferNames, WayRow, WayRows } from '@/features/reader/components/way-on-styles'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import type { ReactNode } from 'react'
import type { IssueDetail, NeighbourIssue } from '../../api/types'
import { IssueName } from '../IssueName'

/** The last row has the way out of an enlarged page before the finds. Both keep their places when the other one is away. */
const Rows = styled(WayRows)`
  grid-template-columns: auto 1fr;

  > * { grid-column: 1 / -1; }
`

/** For a finger, which has no Escape key. It stays when the bars go away. */
const Shrink = styled(Button)`
  && {
    grid-column: 1;
    align-self: end;
  }
  height: 2.75rem;
  border-color: var(--color-border);
  background-color: var(--color-card);
  color: var(--color-card-foreground);

  &:hover { background-color: var(--color-hover); }
  &:active { background-color: var(--color-pressed); }

  @media not (pointer: coarse) { display: none; }
`

const StripCard = styled.div`
  && { grid-column: 2; }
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

const Ending = styled.span`
  ${textRole('body-sm')}
  align-self: center;
  padding: var(--space-xs) var(--space-sm);
  border-radius: var(--radius-md);
  background-color: var(--color-card);
`

interface WayOnProps {
  issue: IssueDetail
  /** The page before the last jump, or null where the lower bar leads back to it. */
  returnPage: number | null
  /** The issue before, offered on the first page. */
  previous: NeighbourIssue | null
  /** The next newer issue, offered on the last page. */
  next: NeighbourIssue | null
  /** Whether the last page of the newest issue is in sight. */
  isEndOfTitle: boolean
  rightToLeft: boolean
  /** What leads through the finds, where the lower bar has no room for it. */
  strip: ReactNode
  /** Leads back to the page that fits, or null while none is enlarged. */
  onShrink: (() => void) | null
  onGoBack: () => void
  onOpenIssue: (issueId: string) => void
  /** Leads to the list of all issues. */
  onOpenTitle: () => void
}

/** The ways out of the shown page that turning does not have. The chevrons point the way that the pages go. */
export function WayOn({
  issue,
  returnPage,
  previous,
  next,
  isEndOfTitle,
  rightToLeft,
  strip,
  onShrink,
  onGoBack,
  onOpenIssue,
  onOpenTitle,
}: WayOnProps) {
  const offers = [
    { label: 'Previous issue', neighbour: previous, isToTheLeft: !rightToLeft },
    { label: 'Next issue', neighbour: next, isToTheLeft: rightToLeft },
  ]

  return (
    <Rows>
      <WayRow>
        {returnPage !== null && <BackOffer to={`page ${returnPage}`} onGoBack={onGoBack} />}
        <AtEnd>
          {offers.map(({ label, neighbour, isToTheLeft }) => neighbour && (
            <Offer key={label} variant="ghost" onClick={() => onOpenIssue(neighbour.publicId)}>
              {isToTheLeft && <ChevronLeft />}
              <OfferNames>
                {label}{' '}
                <OfferedName>
                  <IssueName issue={{ ...neighbour, publication: issue.publication }} textRole="caption" />
                </OfferedName>
              </OfferNames>
              {!isToTheLeft && <ChevronRight />}
            </Offer>
          ))}
          {isEndOfTitle && (
            <>
              <Ending>This is the newest issue.</Ending>
              <Offer variant="ghost" onClick={onOpenTitle}>All issues</Offer>
            </>
          )}
        </AtEnd>
      </WayRow>
      {onShrink && <Shrink variant="ghost" {...STAYS} onClick={onShrink}>Back to the page</Shrink>}
      {strip && <StripCard>{strip}</StripCard>}
    </Rows>
  )
}
