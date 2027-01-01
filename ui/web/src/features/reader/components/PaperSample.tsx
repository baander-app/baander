import styled from 'styled-components'
import type { PagePaper } from '../lib/paper'

/** What white paper looks like. */
const WHITES: Record<PagePaper, string> = {
  printed: '#ffffff',
  warm: 'var(--reader-paper-warm)',
  dimmed: 'var(--reader-paper-dimmed)',
  inverted: '#000000',
}

const Disc = styled.span`
  width: 1rem;
  height: 1rem;
  flex: none;
  border: 1px solid var(--color-input-boundary);
  border-radius: 50%;
`

export const paperSample = (paper: PagePaper) => <Disc style={{ backgroundColor: WHITES[paper] }} />
