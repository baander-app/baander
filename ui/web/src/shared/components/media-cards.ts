import { Link } from 'react-router-dom'
import styled, { css } from 'styled-components'
import { noTextSelection, textRole, touchLine } from '@/shared/theme'

/** The edge of a selected card lies over its cover, which reaches both sides of the card. */
export const cardSelection = css`
  position: relative;

  &[data-selected='true']::after {
    content: '';
    position: absolute;
    inset-block: 0;
    inset-inline-start: 0;
    z-index: 2;
    width: 3px;
    background-color: var(--color-primary);
    pointer-events: none;
  }
`

export const Card = styled.article`
  min-width: 0;
  overflow: hidden;
  background-color: var(--color-card);
  border-radius: var(--radius-lg);
  ${cardSelection}
  ${noTextSelection}
`

const coverControl = css`
  display: block;
  width: 100%;
  padding: 0;
  border: 0;
  background: none;
  cursor: pointer;

  &:focus-visible {
    outline: 2px solid var(--color-ring);
    outline-offset: -2px;
  }
`

export const CoverButton = styled.button`
  ${coverControl}
`

export const CoverLink = styled(Link)`
  ${coverControl}
`

export const CardText = styled.div`
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
  padding: var(--space-sm);
`

export const CardLink = styled(Link)`
  ${textRole('body-sm')}
  display: block;
  min-width: 0;
  /* Room for the ring beside the first and the last letter. */
  margin-inline: calc(-1 * var(--space-xs));
  padding-inline: var(--space-xs);
  overflow: hidden;
  color: var(--color-foreground);
  font-weight: 500;
  text-decoration: none;
  text-overflow: ellipsis;
  white-space: nowrap;
  ${touchLine}

  &:hover {
    text-decoration: underline;
  }

  /* Around the line alone: an outline would include the border that only takes presses, and lie on the next line. */
  &:focus-visible {
    outline: 2px solid transparent;
    outline-offset: -2px;
    box-shadow: inset 0 0 0 2px var(--color-ring);
  }
`

export const CardLine = styled.span`
  ${textRole('caption')}
  display: flex;
  align-items: center;
  gap: var(--space-xs);
  color: var(--color-muted-foreground);
`

/** A line of names, which an ellipsis cuts where they do not fit. */
export const NamesLine = styled(CardLine)`
  display: block;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
`

export const CardGrid = styled.div`
  display: grid;
  grid-template-columns: repeat(auto-fill, minmax(9.5rem, 1fr));
  gap: var(--space-md);
  min-width: 0;

  @media (max-width: 420px) {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
`
