import { useEffect, useEffectEvent, useRef, type CSSProperties } from 'react'
import styled from 'styled-components'
import { Button } from '@/shared/components/ui/button'
import type { Point } from '../lib/geometry'
import { SIGN_WIDTH } from '../lib/thresholds'
import { ringOnPaper, STAYS } from './reader-frame'

/** Long enough to reach the button, in ms. */
const OFFERED_FOR_MS = 8000
const ASK_AGAIN_MS = 1000

/**
 * Hangs beside the ribbon, towards the middle of the page. It stands below the place of the bar also while that is away:
 * the bars come back for a mouse that gets near, and the button must not move from under it.
 */
const Offer = styled(Button)`
  position: absolute;
  top: calc(max(var(--sign-y), var(--upper-bar)) + var(--space-xs));
  left: calc(var(--sign-x) + ${SIGN_WIDTH}px + var(--space-sm));
  border-color: var(--color-border);
  background-color: var(--color-card);
  ${ringOnPaper}

  &:hover { background-color: var(--color-hover); }
  &[data-before] {
    right: calc(100% - var(--sign-x) + var(--space-sm));
    left: auto;
  }

  @media (pointer: coarse) { min-height: 2.75rem; }
`

interface NoteOfferProps {
  label: string
  /** Where the ribbon of the new bookmark hangs. */
  at: Point
  /** Whether that is the left corner of its page. */
  isLeft: boolean
  onPress: () => void
  onEnd: () => void
}

/**
 * Offers the note of a bookmark that was just set, for a while. It stands behind the button of the bookmark in the
 * document, and stays when the bars go away.
 */
export function NoteOffer({ label, at, isLeft, onPress, onEnd }: NoteOfferProps) {
  const button = useRef<HTMLButtonElement>(null)
  const end = useEffectEvent(onEnd)
  useEffect(() => {
    let timer = setTimeout(function pass() {
      if (button.current?.matches(':focus, :hover')) timer = setTimeout(pass, ASK_AGAIN_MS)
      else end()
    }, OFFERED_FOR_MS)

    return () => clearTimeout(timer)
  }, [])

  return (
    <Offer
      ref={button}
      variant="outline"
      size="sm"
      {...STAYS}
      data-before={!isLeft || undefined}
      style={{ '--sign-x': `${at.x}px`, '--sign-y': `${at.y}px` } as CSSProperties}
      onClick={onPress}
    >
      {label}
    </Offer>
  )
}
