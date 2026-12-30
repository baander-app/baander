import styled from 'styled-components'
import { textRole } from '@/shared/theme'

export const Field = styled.label`
  ${textRole('body-sm')}
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
  font-weight: 500;
`

export const Hint = styled.p`
  ${textRole('caption')}
  margin: 0;
  color: var(--color-muted-foreground);
`
