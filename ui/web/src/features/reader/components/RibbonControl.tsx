import { useRef, useSyncExternalStore, type CSSProperties, type MouseEvent } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import { outerEdge, type Point } from '../lib/geometry'
import type { PointerWay } from '../lib/pointer-way'
import { SIGN_WIDTH } from '../lib/thresholds'
import { BookmarkOutline } from './BookmarkSign'
import { ringWithinPaper } from './reader-frame'

/** The side of the button, which a finger has to hit, in px. */
const ROOM = 44

const Ribbon = styled(Button)`
  position: absolute;
  top: max(var(--sign-y), var(--upper-bar));
  left: var(--sign-x);
  width: ${ROOM}px;
  height: ${ROOM}px;
  padding: 0;
  align-items: flex-start;
  transition: opacity 120ms ease-out;
  ${ringWithinPaper}

  &, &:hover, &:active { background-color: transparent; }
  &:active:not(:has([aria-haspopup])) { transform: none; }

  && svg {
    width: ${SIGN_WIDTH}px;
    height: auto;
    transition: opacity 120ms ease-out;
  }
  /* The page has its number there. */
  &:not([data-near], :focus-visible) svg { opacity: 0; }
  &:hover svg { fill: color-mix(in srgb, var(--color-primary) 60%, transparent); }
`

interface RibbonControlProps {
  /** Where the ribbon of the page hangs, or would. */
  at: Point
  /** Whether that is the left corner of its page. */
  isLeft: boolean
  mouse: PointerWay
  label: string
  on: boolean
  /** Whether it opens the note of the bookmark, and removes nothing. */
  opensNote?: boolean
  /** The upper bar has a button for the same page, which is enough for keys and a screen reader. */
  isRepeated: boolean
  /** @param button given when a key pressed it, to get the focus back */
  onPress: (button: HTMLElement | null) => void
}

/**
 * Sets or removes the bookmark of a page at its own corner, or opens its note. It goes away with the bars. The outline
 * for a new bookmark is drawn for a mouse near the corner and for the focus; a finger finds the same room without it.
 */
export function RibbonControl({
  at,
  isLeft,
  mouse,
  label,
  on,
  opensNote = false,
  isRepeated,
  onPress,
}: RibbonControlProps) {
  const ribbon = useRef<HTMLButtonElement>(null)
  // The button hangs from the corner, or from the upper bar where that covers it.
  const isNear = useSyncExternalStore(mouse.subscribe, () => (
    ribbon.current !== null && mouse.isNear({ x: outerEdge(at, isLeft), y: ribbon.current.offsetTop })
  ))

  return (
    <Ribbon
      ref={ribbon}
      variant="ghost"
      aria-label={label}
      aria-pressed={opensNote ? undefined : on}
      aria-haspopup={opensNote ? 'dialog' : undefined}
      aria-hidden={isRepeated || undefined}
      tabIndex={isRepeated ? -1 : undefined}
      data-ribbon=""
      data-near={isNear || undefined}
      style={{ '--sign-x': `${at.x - (ROOM - SIGN_WIDTH) / 2}px`, '--sign-y': `${at.y}px` } as CSSProperties}
      onClick={({ detail, currentTarget }: MouseEvent<HTMLButtonElement>) => onPress(detail === 0 ? currentTarget : null)}
    >
      {!on && <BookmarkOutline />}
    </Ribbon>
  )
}
