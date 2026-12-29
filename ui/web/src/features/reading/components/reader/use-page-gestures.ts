import { useEffect, useRef, type PointerEvent, type RefObject } from 'react'
import type { PageView, Point } from './page-geometry'
import {
  canMove,
  movePage,
  releaseSwipe,
  roomToMove,
  swipePage,
  zoomBy,
  zoomInOrOut,
  zoomTo,
  type ReaderChange,
  type ReaderState,
} from './reader-state'
import {
  DOUBLE_TAP_MS,
  DOUBLE_TAP_REACH,
  DRAG_FROM,
  FLICK_WINDOW_MS,
  WHEEL_NOTCH,
  WHEEL_ZOOM,
} from './reader-thresholds'

interface Moment {
  at: Point
  time: number
}

type Gesture =
  | { kind: 'press'; start: Point; byMouse: boolean }
  | { kind: 'move'; last: Point }
  | { kind: 'swipe'; start: Point; trail: Moment[] }
  | { kind: 'pinch'; start: Point; spread: number; view: PageView }
  | { kind: 'none' }

interface PageGestures {
  stage: RefObject<HTMLDivElement | null>
  state: ReaderState
  change: (change: ReaderChange) => void
  onTap: () => void
}

const LINE_PX = 16

function distance(a: Point, b: Point): number {
  return Math.hypot(a.x - b.x, a.y - b.y)
}

function middle(a: Point, b: Point): Point {
  return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 }
}

/** What a hand does on the pages: a finger turns or moves, two fingers zoom, a mouse moves, the wheel does both. */
export function usePageGestures({ stage, state, change, onTap }: PageGestures) {
  const fingers = useRef(new Map<number, Point>())
  const gesture = useRef<Gesture>({ kind: 'none' })
  const lastTap = useRef<Moment | null>(null)
  const tapWait = useRef<ReturnType<typeof setTimeout>>(undefined)

  const pointAt = (event: { clientX: number; clientY: number }): Point => {
    const box = stage.current?.getBoundingClientRect()

    return { x: event.clientX - (box?.left ?? 0), y: event.clientY - (box?.top ?? 0) }
  }

  useEffect(() => () => clearTimeout(tapWait.current), [])

  // React listens to the wheel passively, which could not keep the browser from zooming the whole page.
  useEffect(() => {
    const element = stage.current
    if (!element) return
    const onWheel = (event: WheelEvent) => {
      event.preventDefault()
      const unit = event.deltaMode === WheelEvent.DOM_DELTA_LINE ? LINE_PX : 1
      if (event.ctrlKey) {
        const box = element.getBoundingClientRect()
        const turned = Math.min(WHEEL_NOTCH, Math.max(-WHEEL_NOTCH, event.deltaY * unit))
        change(zoomBy(Math.exp(-turned * WHEEL_ZOOM), { x: event.clientX - box.left, y: event.clientY - box.top }))
      } else {
        change(movePage({ x: -event.deltaX * unit, y: -event.deltaY * unit }))
      }
    }
    element.addEventListener('wheel', onWheel, { passive: false })

    return () => element.removeEventListener('wheel', onWheel)
  }, [stage, change])

  const tap = (at: Point, time: number, byMouse: boolean) => {
    clearTimeout(tapWait.current)
    const previous = lastTap.current
    if (previous && time - previous.time < DOUBLE_TAP_MS && distance(previous.at, at) < DOUBLE_TAP_REACH) {
      lastTap.current = null
      change(zoomInOrOut(at))
      return
    }
    lastTap.current = { at, time }
    if (!byMouse) tapWait.current = setTimeout(onTap, DOUBLE_TAP_MS)
  }

  /** What a press becomes once the hand has moved. A page with nothing left on that side turns under a finger. */
  const dragged = (start: Point, at: Point, byMouse: boolean): Gesture => {
    const room = roomToMove(state)
    const sideways = Math.abs(at.x - start.x) > Math.abs(at.y - start.y)
    const roomAhead = at.x < start.x ? room.right : room.left
    if (!byMouse && sideways && !roomAhead) return { kind: 'swipe', start, trail: [] }

    return canMove(state) ? { kind: 'move', last: start } : { kind: 'none' }
  }

  const onPointerDown = (event: PointerEvent<HTMLDivElement>) => {
    if (event.button !== 0) return
    event.currentTarget.setPointerCapture(event.pointerId)
    fingers.current.set(event.pointerId, pointAt(event))
    const [first, second] = fingers.current.values()
    if (fingers.current.size === 1) {
      gesture.current = { kind: 'press', start: first, byMouse: event.pointerType === 'mouse' }
    } else if (fingers.current.size === 2) {
      gesture.current = {
        kind: 'pinch',
        start: middle(first, second),
        spread: Math.max(1, distance(first, second)),
        view: state.view,
      }
    }
  }

  const onPointerMove = (event: PointerEvent<HTMLDivElement>) => {
    if (!fingers.current.has(event.pointerId)) return
    const at = pointAt(event)
    fingers.current.set(event.pointerId, at)
    let current = gesture.current
    if (current.kind === 'press' && distance(current.start, at) > DRAG_FROM) {
      current = dragged(current.start, at, current.byMouse)
      gesture.current = current
    }

    if (current.kind === 'pinch') {
      const [first, second] = fingers.current.values()
      const zoom = current.view.zoom * distance(first, second) / current.spread
      change(zoomTo(zoom, current.start, middle(first, second), current.view))
    } else if (current.kind === 'move') {
      change(movePage({ x: at.x - current.last.x, y: at.y - current.last.y }))
      current.last = at
    } else if (current.kind === 'swipe') {
      const time = event.timeStamp
      current.trail = [...current.trail.filter(moment => time - moment.time < FLICK_WINDOW_MS), { at, time }]
      change(swipePage(at.x - current.start.x))
    }
  }

  const release = (event: PointerEvent<HTMLDivElement>, completed: boolean) => {
    if (!fingers.current.delete(event.pointerId)) return
    const done = gesture.current
    // The finger that stays after a pinch goes on moving the page.
    const [staying] = fingers.current.values()
    gesture.current = done.kind === 'pinch' && staying ? { kind: 'move', last: staying } : { kind: 'none' }
    const at = pointAt(event)

    if (done.kind === 'swipe') {
      const [first] = done.trail
      const time = first ? event.timeStamp - first.time : 0
      change(completed ? releaseSwipe(time > 0 ? (at.x - first.at.x) / time : 0) : swipePage(0))
    } else if (done.kind === 'press' && completed) {
      tap(at, event.timeStamp, done.byMouse)
    }
  }

  return {
    onPointerDown,
    onPointerMove,
    onPointerUp: (event: PointerEvent<HTMLDivElement>) => release(event, true),
    onPointerCancel: (event: PointerEvent<HTMLDivElement>) => release(event, false),
  }
}
