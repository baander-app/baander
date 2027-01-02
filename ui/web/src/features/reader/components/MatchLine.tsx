import { Line } from './line-style'

interface MatchLineProps {
  line: readonly { text: string; match: boolean }[]
  /** The language of the words; null while it is not known, and then they are not in that of the application either. */
  language: string | null
}

/** The words around a match. They come from the file, so they are set as text only. */
export function MatchLine({ line, language }: MatchLineProps) {
  return (
    <Line dir="auto" lang={language ?? ''}>
      {line.map(({ text, match }, index) => match ? <mark key={index}>{text}</mark> : text)}
    </Line>
  )
}
