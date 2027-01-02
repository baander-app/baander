import styled from 'styled-components'
import { SIGN_HEIGHT, SIGN_WIDTH } from '../lib/thresholds'

const Ribbon = styled.svg`
  display: block;
  overflow: visible;
  fill: var(--color-primary);
  stroke: var(--color-background);
  stroke-width: 1.5px;
  stroke-linejoin: round;
  paint-order: stroke;
`

const SHAPE = `M0 0 H${SIGN_WIDTH} V${SIGN_HEIGHT} L${SIGN_WIDTH / 2} ${SIGN_HEIGHT - 8} L0 ${SIGN_HEIGHT} Z`

/** Lines of writing, which tell that the bookmark has a note. */
const Writing = styled.path`
  fill: none;
  stroke: var(--color-primary-foreground);
  stroke-width: 2px;
  stroke-linecap: round;
`

interface BookmarkSignProps {
  hasNote?: boolean
  /** As a share of the size on a page. */
  scale?: number
}

/** The ribbon of a bookmarked page. Its edge keeps it apart from a page of the same color. */
export function BookmarkSign({ hasNote = false, scale = 1 }: BookmarkSignProps) {
  return (
    <Ribbon
      width={SIGN_WIDTH * scale}
      height={SIGN_HEIGHT * scale}
      viewBox={`0 0 ${SIGN_WIDTH} ${SIGN_HEIGHT}`}
      aria-hidden="true"
    >
      <path d={SHAPE} />
      {hasNote && <Writing d="M5.5 8 H14.5 M5.5 13 H14.5 M5.5 18 H11" />}
    </Ribbon>
  )
}

const Outline = styled.svg`
  display: block;
  overflow: visible;
  fill: none;
  stroke: var(--color-foreground);
  stroke-width: 1.5px;
  stroke-linejoin: round;

  /* A wider line in the other tone below it, so that one of the two stands out from any paper. */
  > :first-child {
    stroke: var(--color-background);
    stroke-width: 4px;
  }
`

/** Where the ribbon of a page would hang that has none. What the page says there can be read through it. */
export function BookmarkOutline() {
  return (
    <Outline width={SIGN_WIDTH} height={SIGN_HEIGHT} viewBox={`0 0 ${SIGN_WIDTH} ${SIGN_HEIGHT}`} aria-hidden="true">
      <path d={SHAPE} />
      <path d={SHAPE} />
    </Outline>
  )
}
