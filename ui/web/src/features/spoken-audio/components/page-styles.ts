import styled from 'styled-components'
import { Header } from './header-styles'

/** The page of a book or an episode, whose header stays in its place while the rest scrolls below it. */
export const ItemLayout = styled.div`
  display: flex;
  flex-direction: column;
  height: 100%;
  min-width: 0;
  container-type: inline-size;
`

export const ItemHeader = styled(Header)`
  flex-shrink: 0;
  padding: var(--space-md) var(--space-md) var(--space-md) var(--space-sm);

  @container (max-width: 32rem) {
    flex-wrap: wrap;
  }
`

/** In a narrow page the buttons stand below the names, which need the line. */
export const HeaderActions = styled.div`
  display: flex;
  align-items: center;
  gap: var(--space-sm);

  @container (max-width: 32rem) {
    flex-wrap: wrap;
    flex-basis: 100%;
    padding-inline-start: var(--space-sm);

    > :last-child {
      flex: 1;
    }
  }
`
