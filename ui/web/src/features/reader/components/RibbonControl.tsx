import type { CSSProperties, MouseEvent } from 'react'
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
  &[data-on] svg { visibility: hidden; }
`

interface RibbonControlProps {
  /** Where the ribbon of the page hangs, or would. */
  at: Point
  label: string
  on: boolean
  /** Whether it opens the note of the bookmark, and removes nothing. */
  opensNote?: boolean
  /** The upper bar has a button for the same page, which is enough for keys and a screen reader. */
  isRepeated: boolean
  /** @param button given when a key pressed it, to get the focus back */
  onPress: (button: HTMLElement | null) => void
}

/** Sets or removes the bookmark of a page at its own corner, or opens its note. It goes away with the bars. */
export function RibbonControl({ at, label, on, opensNote = false, isRepeated, onPress }: RibbonControlProps) {
  return (
    <Ribbon
      variant="ghost"
      aria-label={label}
      aria-pressed={opensNote ? undefined : on}
      aria-haspopup={opensNote ? 'dialog' : undefined}
      data-on={on || undefined}
      aria-hidden={isRepeated || undefined}
      tabIndex={isRepeated ? -1 : undefined}
      data-ribbon=""
      style={{ '--sign-x': `${at.x - (ROOM - SIGN_WIDTH) / 2}px`, '--sign-y': `${at.y}px` } as CSSProperties}
      onClick={({ detail, currentTarget }: MouseEvent<HTMLButtonElement>) => onPress(detail === 0 ? currentTarget : null)}
    >
      <BookmarkSign />
    </Ribbon>
  )
}
