import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'

/** A finger needs more room than a pointer. */
export const ControlButton = styled(Button)`
  &[aria-pressed="true"] { background-color: var(--color-selected); }

  @media (pointer: coarse) {
    min-width: 2.75rem;
    min-height: 2.75rem;
  }
`
