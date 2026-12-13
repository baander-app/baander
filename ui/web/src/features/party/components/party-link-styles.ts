import styled from 'styled-components'
import { textRole } from '@/shared/theme'

/** The page a party link or a room link opens. */
export const LinkPage = styled.section`
  display: grid;
  align-content: start;
  gap: var(--space-lg);
  max-width: 36rem;
  padding: var(--space-lg);
`

export const LinkHeader = styled.header`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
  overflow-wrap: anywhere;
`

export const LinkTitle = styled.h1`
  margin: 0;
  ${textRole('title-lg')}
  color: var(--color-foreground);
`

export const LinkBody = styled.div`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
`

export const LinkText = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-foreground);
`

export const LinkMuted = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-muted-foreground);
`

export const LinkError = styled.p`
  margin: 0;
  ${textRole('body')}
  color: var(--color-destructive);
`

export const LinkActions = styled.div`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  gap: var(--space-sm);
`
