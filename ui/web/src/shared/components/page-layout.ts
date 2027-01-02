import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { focusVisibleRing, textRole, touchLine } from '@/shared/theme'

export const Page = styled.div`
  display: flex;
  flex-direction: column;
  gap: var(--space-xl);
  height: 100%;
  min-width: 0;
  position: relative;
  overflow-y: auto;
  padding: var(--space-lg);
`

export const PageHeader = styled.header`
  display: flex;
  flex-wrap: wrap;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-md);
`

export const PageTitle = styled.h1`
  ${textRole('title-lg')}
  margin: 0;
`

export const Section = styled.section`
  display: grid;
  gap: var(--space-md);
  min-width: 0;
`

export const SectionTitle = styled.h2`
  ${textRole('title')}
  margin: 0;
`

export const TextLink = styled(Link)`
  ${textRole('body-sm')}
  width: fit-content;
  color: var(--color-accent-text);
  text-decoration: none;
  ${focusVisibleRing}
  ${touchLine}

  &:hover {
    text-decoration: underline;
  }
`

export const PageMessage = styled.p`
  ${textRole('body')}
  margin: 0;
  color: var(--color-muted-foreground);
`
