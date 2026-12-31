import styled from 'styled-components'
import type { MemberMark } from '../lib/marks'
import { colorsOf, markColorsOfMood } from './highlight-colors'
import { Line } from './line-style'
import { NoteLines } from './NoteLines'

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
export function MarkLines({ mark: { note, text, color } }: { mark: Pick<MemberMark, 'note' | 'text' | 'color'> }) {
  if (text === null || color === null) return note && <NoteLines>{note}</NoteLines>

  return (
    <Lines>
      <Marked data-highlight={color} style={colorsOf(color)}>
        <NoteLines>{text}</NoteLines>
      </Marked>
      {note && <NoteLines>{note}</NoteLines>}
    </Lines>
  )
}
