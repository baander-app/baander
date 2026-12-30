import styled from 'styled-components'
import { textRole } from '@/shared/theme'

export const Panel = styled.div`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
  padding-bottom: var(--space-md);
`

export const Names = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
  overflow-wrap: anywhere;

  h2, p {
    margin: 0;
  }
`

export const Facts = styled.p`
  ${textRole('caption')}
  color: var(--color-muted-foreground);
`

export const Actions = styled.div`
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-sm);
`

/** What administrators see below the details. */
export const Administration = styled.section`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
  border-top: 1px solid var(--color-border);
  padding-top: var(--space-md);
`

export const AdministrationTitle = styled.h3`
  ${textRole('body')}
  margin: 0;
  font-weight: 600;
`
