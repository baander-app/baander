import styled from 'styled-components'
import { textRole } from '@/shared/theme'

export const Line = styled.span`
  ${textRole('body-sm')}
  min-width: 0;
  color: var(--color-muted-foreground);
  overflow-wrap: anywhere;

  mark {
    background: none;
    color: var(--color-foreground);
    font-weight: 600;
  }
`
