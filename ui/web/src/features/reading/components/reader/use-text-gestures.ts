import { useRef, type MouseEvent, type PointerEvent } from 'react'
import type { Point } from '@/features/reader/lib/geometry'
import { edgeWidth } from '../../../../../../book-view/src/index.ts'
import {
  releaseSwipe,
  sideOfNext,
  spreadsAround,
  swipePage,
  turnPage,
  type ReaderChange,
  type ReaderState,
} from './reader-state'
import { DRAG_FROM } from './reader-thresholds'
import { speedAtEnd, withMoment, type Moment } from './swipe-trail'

interface TextGestures {
  state: ReaderState
  change: (change: ReaderChange) => void
  onTap: () => void
}

interface Press {
  start: Point
  /** Null until the finger has gone sideways. */
  trail: Moment[] | null
}

const isSelecting = () => document.getSelection()?.isCollapsed === false

const isOnButton = ({ target }: { target: EventTarget }) => target instanceof Element && target.closest('button') !== null

/** What a finger does on the text in the place of the pages: it turns as on them, and the browser scrolls up and down. */
export function useTextGestures({ state, change, onTap }: TextGestures) {
  const press = useRef<Press | null>(null)
  /** Whether the press has turned the page, so that its click does nothing else. */
  const isDone = useRef(false)

  /** The step that a tap at the edge asks for, or null in the middle and where nothing follows. */
  const stepAt = ({ clientX, currentTarget }: PointerEvent): 1 | -1 | null => {
    const { width } = state.stage
    const edge = edgeWidth(width, 1)
    const x = clientX - currentTarget.getBoundingClientRect().left
    if (x >= edge && x <= width - edge) return null
    const step = (x < edge ? -1 : 1) === sideOfNext(state) ? 1 : -1
    const { before, after } = spreadsAround(state)

    return (step === 1 ? after : before) ? step : null
  }

  const onPointerDown = (event: PointerEvent) => {
    isDone.current = false
    if (press.current?.trail) change(swipePage(0))
    const isFinger = event.isPrimary && event.pointerType !== 'mouse'
    press.current = isFinger && !isOnButton(event)
      ? { start: { x: event.clientX, y: event.clientY }, trail: null }
      : null
  }

  const onPointerMove = ({ clientX: x, clientY: y, timeStamp: time }: PointerEvent) => {
    if (!press.current) return
    const { start, trail } = press.current
    if (!trail) {
      if (Math.hypot(x - start.x, y - start.y) <= DRAG_FROM) return
      if (isSelecting() || Math.abs(x - start.x) <= Math.abs(y - start.y)) {
        press.current = null
        return
      }
    }
    press.current = { start, trail: withMoment(trail ?? [], { at: { x, y }, time }) }
    change(swipePage(x - start.x))
  }

  const onPointerUp = (event: PointerEvent) => {
    const done = press.current
    press.current = null
    if (!done) return
    const { clientX: x, clientY: y, timeStamp: time } = event
    const step = done.trail || isSelecting() ? null : stepAt(event)
    if (done.trail) change(releaseSwipe(speedAtEnd(done.trail, { at: { x, y }, time })))
    else if (step !== null) change(turnPage(step))
    isDone.current = done.trail !== null || step !== null
  }

  const onPointerCancel = () => {
    if (press.current?.trail) change(swipePage(0))
    press.current = null
  }

  const onClick = (event: MouseEvent) => {
    if (!isDone.current && !isOnButton(event) && !isSelecting()) onTap()
  }

  return { onPointerDown, onPointerMove, onPointerUp, onPointerCancel, onClick }
}
