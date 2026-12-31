import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { iconControlOn } from '@/shared/theme'

/** A finger needs more room than a pointer. */
export const ControlButton = styled(Button)`
  position: relative;

  &[data-on='true'] { ${iconControlOn} }

  @media (pointer: coarse) {
    min-width: 2.75rem;
    min-height: 2.75rem;
  }
`
