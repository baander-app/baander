import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { textRole } from '@/shared/theme'

export const MoviePageContainer = styled.div`
  height: 100%;
  position: relative;
  overflow-y: auto;
  padding: var(--space-lg);
  display: flex;
  flex-direction: column;
  gap: var(--space-xl);
  min-width: 0;
`

export const MoviePageHeader = styled.header`
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: var(--space-md);
  flex-wrap: wrap;
`

export const MoviePageTitle = styled.h1`
  ${textRole('title-lg')}
  margin: 0;
  overflow-wrap: anywhere;
`

export const MovieSectionTitle = styled.h2`
  ${textRole('title')}
  margin: 0;
`

export const MovieDescription = styled.p`
  ${textRole('body')}
  color: var(--color-muted-foreground);
  margin: var(--space-sm) 0 0;
`

export const MovieActions = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);
  flex-wrap: wrap;
`

export const MovieLink = styled(Link)`
  ${textRole('body-sm')}
  color: var(--color-accent-text);
  text-decoration: none;
  &:hover { text-decoration: underline; }
  &:focus-visible { outline: 2px solid var(--color-ring); outline-offset: 4px; }
`

export const MovieGrid = styled.div`
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(150px, 1fr));
  gap: var(--space-lg);
  min-width: 0;
  @media (max-width: 420px) {
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: var(--space-md);
  }
`

export const MovieGroupGrid = styled.div`
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(min(100%, 230px), 1fr));
  gap: var(--space-md);
`
