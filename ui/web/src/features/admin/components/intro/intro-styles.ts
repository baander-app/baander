import styled from 'styled-components'
import { textRole } from '@/shared/theme'

export const IntroStack = styled.div`
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  min-width: 0;
`

export const IntroRow = styled.div`
  display: flex;
  align-items: center;
  flex-wrap: wrap;
  gap: 0.75rem;
`

export const IntroText = styled.p`
  margin: 0;
  overflow-wrap: anywhere;
  ${textRole('body-sm')}
`

export const IntroHint = styled(IntroText)`
  color: var(--color-muted-foreground);
`

export const IntroError = styled(IntroText)`
  color: var(--color-destructive);
`

export const IntroLabel = styled.label`
  display: flex;
  align-items: center;
  gap: 0.75rem;
  ${textRole('body-sm')}
`
