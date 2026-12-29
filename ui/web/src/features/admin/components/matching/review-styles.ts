import styled from 'styled-components'
import { textRole } from '@/shared/theme'

export const Section = styled.section`
  display: flex;
  flex-direction: column;
  gap: 1rem;
  min-width: 0;
`

export const Heading = styled.h2`
  ${textRole('subtitle')}
`

export const Scroll = styled.div`
  overflow-x: auto;
`

export const Table = styled.table`
  width: 100%;
  border-collapse: collapse;
  ${textRole('body-sm')}
  th, td {
    padding: 0.75rem;
    text-align: left;
    border-bottom: 1px solid var(--color-border);
  }
  th {
    ${textRole('caption')}
    color: var(--color-muted-foreground);
  }
`

export const Path = styled.div`
  ${textRole('mono-sm')}
  overflow-wrap: anywhere;
  color: var(--color-muted-foreground);
`

export const Status = styled.p`
  ${textRole('body-sm')}
  margin: 0;
`

export const Failure = styled(Status)`
  color: var(--color-destructive);
`
