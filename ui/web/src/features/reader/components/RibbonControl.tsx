import type { CSSProperties } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import type { Point } from '../lib/geometry'
import { SIGN_WIDTH } from '../lib/thresholds'
import { BookmarkSign } from './BookmarkSign'
import { ringOnPaper } from './reader-frame'

/** The side of the button, which a finger has to hit, in px. */
const ROOM = 44

/** The ribbon of a page that has none yet: it shows on white and on black paper without hiding the page. */
const Ribbon = styled(Button)`
  position: absolute;
  top: max(var(--sign-y), var(--upper-bar));
  left: var(--sign-x);
  width: ${ROOM}px;
  height: ${ROOM}px;
  padding: 0;
  align-items: flex-start;
  transition: opacity 120ms ease-out;
  ${ringOnPaper}

  &, &:hover, &:active { background-color: transparent; }
  &:active:not(:has([aria-haspopup])) { transform: none; }

  && svg {
    width: ${SIGN_WIDTH}px;
    height: auto;
    fill: color-mix(in srgb, var(--color-background) 45%, transparent);
    stroke: var(--color-foreground);
  }
  &:hover svg { fill: color-mix(in srgb, var(--color-primary) 60%, transparent); }
  &[aria-pressed='true'] svg { visibility: hidden; }
`

interface RibbonControlProps {
  /** Where the ribbon of the page hangs, or would. */
  at: Point
  label: string
  on: boolean
  /** The upper bar has a button for the same page, which is enough for keys and a screen reader. */
  isRepeated: boolean
  onPress: () => void
}

/** Sets or removes the bookmark of one of two pages at its own corner. It goes away with the bars. */
export function RibbonControl({ at, label, on, isRepeated, onPress }: RibbonControlProps) {
  return (
    <Ribbon
      variant="ghost"
      aria-label={label}
      aria-pressed={on}
      aria-hidden={isRepeated || undefined}
      tabIndex={isRepeated ? -1 : undefined}
      data-ribbon=""
      style={{ '--sign-x': `${at.x - (ROOM - SIGN_WIDTH) / 2}px`, '--sign-y': `${at.y}px` } as CSSProperties}
      onClick={onPress}
    >
      <BookmarkSign />
    </Ribbon>
  )
}
