import type { MatchingPage } from '../../api/types'
import { Line } from './line-style'

/** The words around a match. They come from the file, so they are set as text only. */
export function MatchLine({ line }: Pick<MatchingPage, 'line'>) {
  return (
    <Line dir="auto">
      {line.map(({ text, match }, index) => match ? <mark key={index}>{text}</mark> : text)}
    </Line>
  )
}
