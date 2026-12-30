import styled from 'styled-components'
import { Line } from './search/line-style'

const Clamped = styled(Line)`
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  white-space: pre-line;
`

/** The first two lines of a member's note, as text only. */
export function NoteLines({ children }: { children: string }) {
  return <Clamped dir="auto">{children}</Clamped>
}
