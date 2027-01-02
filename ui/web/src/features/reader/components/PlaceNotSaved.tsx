import styled from 'styled-components'
import { textRole } from '@/shared/theme'
import { Announcement } from './Announcement'

const NOT_SAVED = 'Your place could not be saved yet.'

/** Lies on the edge of the lower bar, which has no room of its own for it on a phone. */
const Line = styled.p`
  ${textRole('caption')}
  position: absolute;
  bottom: var(--lower-bar);
  left: 0;
  margin: 0;
  padding: var(--space-xs) var(--space-md);
  border-top: 1px solid var(--color-border);
  border-right: 1px solid var(--color-border);
  border-top-right-radius: var(--radius-md);
  background-color: var(--color-card);
  color: var(--color-card-foreground);
`

export function PlaceNotSaved({ isLost }: { isLost: boolean }) {
  return (
    <>
      {/* A screen reader tells what changes in a region that it knows already. */}
      <Announcement text={isLost ? NOT_SAVED : ''} />
      {isLost && <Line aria-hidden="true">{NOT_SAVED}</Line>}
    </>
  )
}
