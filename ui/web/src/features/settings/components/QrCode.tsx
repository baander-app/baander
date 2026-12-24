import styled from 'styled-components'
import { encode } from 'uqr'

/** Dark modules on white in every theme, since many scanners do not read an inverted code. */
const Frame = styled.svg`
  display: block;
  width: 100%;
  max-width: 12.5rem;
  aspect-ratio: 1;
  border-radius: var(--radius-md);
  background-color: #fff;
  shape-rendering: crispEdges;
`

/** The light modules a scanner needs around the code. */
const BORDER = 4

export function QrCode({ text, label }: { text: string, label: string }) {
  const { data, size } = encode(text, { ecc: 'M', border: BORDER })
  const modules = data
    .flatMap((row, y) => row.map((dark, x) => (dark ? `M${x} ${y}h1v1h-1z` : '')))
    .join('')

  return (
    <Frame role="img" aria-label={label} viewBox={`0 0 ${size} ${size}`}>
      <path d={modules} fill="#000" />
    </Frame>
  )
}
