import styled from 'styled-components'
import { textRole } from '@/shared/theme'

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

/** Goes with the bars, and goes away for good once a report came through. */
export function PlaceNotSaved() {
  return <Line role="status">Your place could not be saved yet.</Line>
}
