import { ChevronRight, ChevronLeft } from 'lucide-react'
import styled from 'styled-components'
import { BackOffer } from '@/features/reader/components/BackOffer'
import { STAYS } from '@/features/reader/components/reader-frame'
import { Offer, OfferedName, OfferNames, WayRows } from '@/features/reader/components/way-on-styles'
import { textRole } from '@/shared/theme'
import type { ReactNode, Ref } from 'react'
import type { IssueDetail, NeighbourIssue } from '../../api/types'
import { IssueName } from '../IssueName'

/** What fits beside the way out of an enlarged page stands there. The finds come last, so that they stay under the finger that steps. */
const Rows = styled(WayRows)`
  display: flex;
  flex-wrap: wrap;
  align-items: flex-end;
`

/** A finger has no Escape key, so it finds the button also while the bars are away. */
const Shrink = styled(Offer)`
  transition: opacity 120ms ease-out;

  @media (pointer: coarse) { [data-rested] && { pointer-events: auto; } }
  @media not (pointer: coarse) {
    [data-rested] && {
      opacity: 0;
      pointer-events: none;
    }
  }
`

const StripCard = styled.div`
  margin-inline-start: auto;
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
  ref: Ref<HTMLDivElement>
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
  ref,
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
    <Rows ref={ref}>
      {onShrink && <Shrink variant="ghost" {...STAYS} onClick={onShrink}>Whole page</Shrink>}
      {returnPage !== null && <BackOffer to={`page ${returnPage}`} onGoBack={onGoBack} />}
      {(isEndOfTitle || offers.some(({ neighbour }) => neighbour)) && (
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
      )}
      {strip && <StripCard>{strip}</StripCard>}
    </Rows>
  )
}
