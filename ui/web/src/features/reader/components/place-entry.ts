import styled from 'styled-components'
import { CardLine, NamesLine } from '@/shared/components/media-cards'
import { Button } from '@/shared/components/ui/button'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { textRole } from '@/shared/theme'
import { Line } from './line-style'

/** A place in a list of the panel, with a line of its text or of the member's note. */
export const PlaceButton = styled(Button)`
  display: grid;
  width: 100%;
  min-width: 0;
  height: auto;
  flex-shrink: 1;
  justify-content: stretch;
  gap: 0;
  padding: var(--space-sm);
  text-align: start;
  white-space: normal;

  &:hover { background-color: var(--color-hover); }
  &[aria-current] { background-color: var(--color-selected); }
  &:is(:hover, [aria-current]) :is(${Line}, ${CardLine}, ${NamesLine}) { color: var(--color-state-muted-foreground); }

  @media (pointer: coarse) {
    min-height: 2.75rem;
    align-content: center;
  }
`

export const PlaceName = styled.span`
  ${textRole('mono-sm')}
`

export const FoundPlaces = styled.ol`
  display: grid;
  gap: 2px;
  margin: 0 calc(-1 * var(--space-sm));
  padding: 0;
  list-style: none;
`

export const LoadingPlace = styled(Skeleton)`
  width: 100%;
  height: 4rem;
`
