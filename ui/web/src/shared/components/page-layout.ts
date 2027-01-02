import { Link } from 'react-router-dom'
import styled from 'styled-components'
import { focusVisibleRing, textRole, touchLine } from '@/shared/theme'

export const CONTENT_ID = 'content'

/** The main area beside a navigation, past which `SkipLink` leads to it. */
export const MainArea = styled.main.attrs({ id: CONTENT_ID })`
  position: relative;
  flex: 1;
  min-width: 0;
  overflow-y: auto;

  /* It reaches to the edges of the window, which would cut off a ring around it. */
  &:focus-visible {
    outline: 2px solid var(--color-ring);
    outline-offset: -2px;
  }
`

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
