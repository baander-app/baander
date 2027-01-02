import styled from 'styled-components'
import { Line } from './line-style'

const Clamped = styled(Line)`
  display: -webkit-box;
  overflow: hidden;
  -webkit-box-orient: vertical;
  -webkit-line-clamp: 2;
  white-space: pre-line;
`

interface NoteLinesProps {
  children: string
  /** Of words that are not the member's own. */
  language?: string | null
}

/** The first two lines of a member's note, or of the words at a place, as text only. */
export function NoteLines({ children, language }: NoteLinesProps) {
  return <Clamped dir="auto" lang={language ?? undefined}>{children}</Clamped>
}
