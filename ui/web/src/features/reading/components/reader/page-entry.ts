import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { textRole } from '@/shared/theme'
import { Line } from '../search/line-style'

/** A page in a list of the panel, with a line of its text or of the member's note. */
export const PageButton = styled(Button)`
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
  &:is(:hover, [aria-current]) ${Line} { color: var(--color-state-muted-foreground); }

  @media (pointer: coarse) {
    min-height: 2.75rem;
    align-content: center;
  }
`

export const PageNumber = styled.span`
  ${textRole('mono-sm')}
`
