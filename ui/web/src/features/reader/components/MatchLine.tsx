import { Line } from './line-style'

interface MatchLineProps {
  line: readonly { text: string; match: boolean }[]
}

/** The words around a match. They come from the file, so they are set as text only. */
export function MatchLine({ line }: MatchLineProps) {
  return (
    <Line dir="auto">
      {line.map(({ text, match }, index) => match ? <mark key={index}>{text}</mark> : text)}
    </Line>
  )
}
