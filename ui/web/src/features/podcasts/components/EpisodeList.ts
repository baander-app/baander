import styled from 'styled-components'

/** A list of `EpisodeRow`, whose fill reaches as far beyond the text as its corners need. */
export const EpisodeList = styled.ul`
  display: grid;
  gap: 2px;
  min-width: 0;
  margin: 0 calc(-1 * var(--space-sm));
  padding: 0;
  list-style: none;
`
