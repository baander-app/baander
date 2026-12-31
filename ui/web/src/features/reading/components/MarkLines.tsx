import styled from 'styled-components'
import type { PageMark } from '../api/types'
import { isHighlight } from '../lib/page-marks'
import { colorsOf, markColorsOfMood } from './highlight-colors'
import { NoteLines } from './NoteLines'
import { Line } from './search/line-style'

const Lines = styled.span`
  ${markColorsOfMood}
  display: grid;
  gap: var(--space-xs);
  min-width: 0;
`

/** The bar beside a passage has its color: the fill, since the line alone would make yellow look brown. */
const Marked = styled.span`
  display: grid;
  grid-template-columns: 0.5rem minmax(0, 1fr);
  gap: var(--space-sm);

  &::before {
    content: '';
    border: 1px solid var(--line);
    border-radius: 2px;
    background-color: var(--fill);
  }

  ${Line} { color: var(--color-foreground); }
`

/** The passage of a highlight with its color, and below it the member's note. */
export function MarkLines({ mark }: { mark: PageMark }) {
  if (!isHighlight(mark)) return mark.note && <NoteLines>{mark.note}</NoteLines>

  return (
    <Lines>
      <Marked data-highlight={mark.color} style={colorsOf(mark.color)}>
        <NoteLines>{mark.text}</NoteLines>
      </Marked>
      {mark.note && <NoteLines>{mark.note}</NoteLines>}
    </Lines>
  )
}
