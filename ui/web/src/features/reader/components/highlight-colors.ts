import type { CSSProperties } from 'react'
import { css } from 'styled-components'
import type { HighlightColor } from '../lib/marks'

const NAMES = [
  ...['yellow', 'green', 'blue', 'pink'].flatMap(color => [`${color}-fill`, `${color}-line`]),
  'fill-opacity',
  'find',
  'edge',
  'selection',
  'selection-opacity',
  'cursor',
]

const from = (paper: 'light' | 'inverted') => NAMES.map(name => `--mark-${name}: var(--reader-marks-${paper}-${name});`).join('\n')

/** The two colors of one highlight, as `--fill` and `--line`. */
export function colorsOf(color: HighlightColor): CSSProperties {
  return { '--fill': `var(--mark-${color}-fill)`, '--line': `var(--mark-${color}-line)` } as CSSProperties
}

/** The colors of what lies on a page, for the paper that the element names in `data-paper`. */
export const markColorsOfPaper = css`
  ${from('light')}
  &[data-paper='inverted'] { ${from('inverted')} }
`

/** The colors of the marks in a list, which stand on the mood instead of a paper. */
export const markColorsOfMood = css`
  ${from('light')}
  :root[data-theme='dark'] &, :root:not([data-theme]) & { ${from('inverted')} }
`
