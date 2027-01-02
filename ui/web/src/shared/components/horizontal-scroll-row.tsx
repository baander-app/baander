import { useEffect, useImperativeHandle, useRef, useState, type ComponentProps, type RefObject } from 'react'
import { ChevronLeft, ChevronRight } from 'lucide-react'
import styled from 'styled-components'
import { useMediaQuery } from '@/shared/hooks/use-media-query'
import { Button } from './ui/button'

/** The share of its width that an arrow moves the row by, so that an entry which was cut off is whole after it. */
const STEP = 0.85

/** The room for the ring around an entry, in px. Less than this beyond an edge is no entry. */
const RING_ROOM = 4

const Frame = styled.div`
  position: relative;
  min-width: 0;
`

const Scroller = styled.div`
  display: flex;
  gap: 0.75rem;
  /* The ring of an entry lies around it, where the scroller would cut it off. */
  margin: -${RING_ROOM}px -${RING_ROOM}px 0;
  padding: ${RING_ROOM}px ${RING_ROOM}px 0.5rem;
  overflow-x: auto;
  scrollbar-width: none;
  -ms-overflow-style: none;

  &::-webkit-scrollbar {
    display: none;
  }
`

/** Stands in the margin of the page, so that it lies on no entry and on none of its buttons. */
const ArrowButton = styled(Button)`
  position: absolute;
  top: calc(50% - 2rem);
  width: calc(var(--space-lg) - ${RING_ROOM}px);
  height: 4rem;
  padding: 0;

  &:hover { background-color: var(--color-hover); }
  &:active:not(:has([aria-haspopup])) { transform: none; background-color: var(--color-pressed); }
`

interface ArrowProps {
  side: 'left' | 'right'
  row: RefObject<HTMLElement | null>
}

/** Keys scroll a row with the focus, and fingers by themselves, so this is for a mouse alone. */
function Arrow({ side, row }: ArrowProps) {
  const reducedMotion = useMediaQuery('(prefers-reduced-motion: reduce)')
  const move = () => {
    if (!row.current) return
    const step = STEP * row.current.clientWidth
    row.current.scrollBy({ left: side === 'left' ? -step : step, behavior: reducedMotion ? 'instant' : 'smooth' })
  }

  return (
    <ArrowButton
      variant="ghost"
      aria-hidden="true"
      tabIndex={-1}
      data-arrow={side}
      style={{ [side]: 'calc(-1 * var(--space-lg))' }}
      // A press would take the focus to what a screen reader does not know and what goes away at the end of the row.
      onMouseDown={event => event.preventDefault()}
      onClick={move}
    >
      {side === 'left' ? <ChevronLeft /> : <ChevronRight />}
    </ArrowButton>
  )
}

/** Entries in one line, which scrolls where they do not fit. A mouse over it has an arrow on each side that hides some. */
export function HorizontalScrollRow({ ref, ...props }: ComponentProps<'div'>) {
  const row = useRef<HTMLDivElement>(null)
  useImperativeHandle(ref, () => row.current!)
  const [isUnderMouse, setIsUnderMouse] = useState(false)
  const [hides, setHides] = useState({ left: false, right: false })

  useEffect(() => {
    const element = row.current
    if (!isUnderMouse || !element) return
    const look = () => {
      const { scrollLeft, scrollWidth, clientWidth } = element
      setHides({ left: scrollLeft > RING_ROOM, right: scrollWidth - clientWidth - scrollLeft > RING_ROOM })
    }
    // It tells the first size at once, and another one when the panel beside the page opens under the mouse.
    const sizes = new ResizeObserver(look)
    sizes.observe(element)
    // Entries that come or go change what the row hides, but neither its own size nor where it stands.
    const entries = new MutationObserver(look)
    entries.observe(element, { childList: true, subtree: true, attributeFilter: ['style'] })
    element.addEventListener('scroll', look, { passive: true })

    return () => {
      sizes.disconnect()
      entries.disconnect()
      element.removeEventListener('scroll', look)
    }
  }, [isUnderMouse])

  return (
    <Frame
      onPointerEnter={({ pointerType }) => setIsUnderMouse(pointerType === 'mouse')}
      onPointerLeave={() => setIsUnderMouse(false)}
    >
      <Scroller ref={row} {...props} />
      {isUnderMouse && hides.left && <Arrow side="left" row={row} />}
      {isUnderMouse && hides.right && <Arrow side="right" row={row} />}
    </Frame>
  )
}
