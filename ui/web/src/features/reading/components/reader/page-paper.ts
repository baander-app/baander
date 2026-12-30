import styled, { css } from 'styled-components'

/** Turns the lightness of a page's picture round. The reader says its paper in `data-paper`. */
export const invertedPaper = css`
  [data-paper='inverted'] & { filter: var(--reader-paper-inverted); }
`

/** Multiplies the picture that it covers. Both stand in an element with `isolation: isolate`. */
export const PaperTint = styled.span`
  position: absolute;
  inset: 0;
  display: none;
  mix-blend-mode: multiply;
  pointer-events: none;

  [data-paper='warm'] & {
    display: block;
    background-color: var(--reader-paper-warm);
  }

  [data-paper='dimmed'] & {
    display: block;
    background-color: var(--reader-paper-dimmed);
  }
`
