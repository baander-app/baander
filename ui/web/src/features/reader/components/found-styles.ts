import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { CardLine, NamesLine } from '@/shared/components/media-cards'
import { Skeleton } from '@/shared/components/ui/skeleton'
import { focusVisibleRing } from '@/shared/theme'
import { Line } from './line-style'
import { PrintedCover } from './PrintedCover'

export const FoundItems = styled.div`
  display: grid;
  gap: var(--space-md);
  max-width: 60rem;
`

export const FoundItem = styled.article`
  display: grid;
  grid-template-columns: 5rem minmax(0, 1fr);
  gap: var(--space-md);
  padding: var(--space-md);
  border-radius: var(--radius-lg);
  background-color: var(--color-card);

  @media (max-width: 767px) { grid-template-columns: 3.5rem minmax(0, 1fr); }
`

export const FoundCover = styled(PrintedCover)`
  border-radius: var(--radius-sm);
`

export const Found = styled.div`
  display: grid;
  align-content: start;
  gap: var(--space-sm);
  min-width: 0;
`

export const FoundNames = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
`

export const FoundList = styled.ul`
  display: grid;
  gap: 2px;
  margin: 0 calc(-1 * var(--space-sm));
  padding: 0;
  list-style: none;
`

/** A place that holds the words, with a line of its text. */
export const FoundLink = styled(Link)`
  display: grid;
  padding: var(--space-xs) var(--space-sm);
  border-radius: var(--radius-md);
  color: var(--color-foreground);
  text-decoration: none;
  ${focusVisibleRing}

  &:hover { background-color: var(--color-hover); }
  &:hover :is(${Line}, ${CardLine}, ${NamesLine}) { color: var(--color-state-muted-foreground); }

  @media (pointer: coarse) { min-height: 2.75rem; align-content: center; }
`

export const LoadingFound = styled(Skeleton)`
  width: 100%;
  height: 9rem;
  border-radius: var(--radius-lg);
`
