import styled from 'styled-components'
import { textRole } from '@/shared/theme'

/** Names a group within a panel of the reader. */
export const PanelHeading = styled.h3`
  ${textRole('body-sm')}
  margin: 0;
  color: var(--color-muted-foreground);
  font-weight: 600;
`
