import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'

/** The row above the lower bar. */
export const WayRow = styled.div`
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

/** The place of the way back in the lower bar. It is kept free, so that the slider beside it keeps its length under a pointer. */
export const BackPlace = styled.div`
  display: flex;
  width: 9.5rem;
  flex: none;
`

export const Offer = styled(Button)`
  position: relative;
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

  /* A finger gets 44 px, also in a bar whose rows are no higher. */
  @media (pointer: coarse) {
    &::after {
      content: '';
      position: absolute;
      inset: -0.25rem 0;
    }
  }
`
