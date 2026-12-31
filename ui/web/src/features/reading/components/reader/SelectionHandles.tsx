import { useRef, type PointerEvent } from 'react'
import styled from 'styled-components'
import type { Point, SheetPlace } from './page-geometry'

const KNOB = 14

/** As large as a finger needs, with the knob in its middle. */
const Handle = styled.div`
  position: absolute;
  top: 0;
  left: 0;
  display: grid;
  width: 2.75rem;
  height: 2.75rem;
  margin: -1.375rem 0 0 -1.375rem;
  place-items: center;
  touch-action: none;

  &::after {
    content: '';
    width: ${KNOB}px;
    height: ${KNOB}px;
    border: 2px solid var(--mark-edge);
    border-radius: 9999px;
    background-color: var(--mark-cursor);
  }
`

/**
 * Keeps the touch from the browser, which React's own listener cannot. Of a finger that lets go while it
 * moves, the browser would make a flick, and it takes a tap in the next second for the end of that flick.
 */
function takeTouch(handle: HTMLElement | null) {
  const take = (event: TouchEvent) => event.preventDefault()
  handle?.addEventListener('touchstart', take, { passive: false })

  return () => handle?.removeEventListener('touchstart', take)
}

export type HandleName = 'start' | 'end'

interface SelectionHandlesProps {
  /** The first and the last line of the selection on the stage. */
  first: SheetPlace
  last: SheetPlace
  onTake: () => void
  /** @param point where the end of the selection goes, which is not under the finger but where the knob would touch the line */
  onDrag: (handle: HandleName, point: Point) => void
  onLetGo: () => void
}

/** The two ends of what a finger selected. Keys and a mouse change a selection without them. */
export function SelectionHandles({ first, last, onTake, onDrag, onLetGo }: SelectionHandlesProps) {
  /** What the finger is away from the middle of the line that it changes. */
  const grip = useRef<Point | null>(null)
  const ends = [
    { name: 'start', x: first.left, line: first },
    { name: 'end', x: last.left + last.width, line: last },
  ] as const

  const letGo = () => {
    if (!grip.current) return
    grip.current = null
    onLetGo()
  }

  return ends.map(({ name, x, line }) => (
    <Handle
      key={name}
      ref={takeTouch}
      aria-hidden="true"
      data-handle={name}
      style={{ transform: `translate(${x}px, ${line.top + line.height + KNOB / 2}px)` }}
      onPointerDown={(event: PointerEvent<HTMLDivElement>) => {
        event.currentTarget.setPointerCapture(event.pointerId)
        grip.current = { x: event.clientX - x, y: event.clientY - (line.top + line.height / 2) }
        onTake()
      }}
      onPointerMove={(event: PointerEvent<HTMLDivElement>) => {
        if (grip.current) onDrag(name, { x: event.clientX - grip.current.x, y: event.clientY - grip.current.y })
      }}
      onPointerUp={letGo}
      onPointerCancel={letGo}
    />
  ))
}
