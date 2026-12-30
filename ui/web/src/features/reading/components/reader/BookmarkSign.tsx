import styled from 'styled-components'
import { SIGN_HEIGHT, SIGN_WIDTH } from './reader-thresholds'

const Ribbon = styled.svg`
  display: block;
  overflow: visible;
  fill: var(--color-primary);
  stroke: var(--color-background);
  stroke-width: 1.5px;
  stroke-linejoin: round;
  paint-order: stroke;
`

interface BookmarkSignProps {
  /** As a share of the size on a page. */
  scale?: number
}

/** The ribbon of a bookmarked page. Its edge keeps it apart from a page of the same color. */
export function BookmarkSign({ scale = 1 }: BookmarkSignProps) {
  return (
    <Ribbon
      width={SIGN_WIDTH * scale}
      height={SIGN_HEIGHT * scale}
      viewBox={`0 0 ${SIGN_WIDTH} ${SIGN_HEIGHT}`}
      aria-hidden="true"
    >
      <path d={`M0 0 H${SIGN_WIDTH} V${SIGN_HEIGHT} L${SIGN_WIDTH / 2} ${SIGN_HEIGHT - 8} L0 ${SIGN_HEIGHT} Z`} />
    </Ribbon>
  )
}
