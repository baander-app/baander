import { useEffect, useEffectEvent, useRef, useState, type MouseEvent, type PointerEvent, type RefObject } from 'react'
import type { Point } from '@/features/reader/lib/geometry'
import { WheelTurns } from '../../../../../../book-view/src/index.ts'
import {
  canMove,
  dragPage,
  fitColumn,
  isScrolled,
  movePage,
  pressKey,
  releaseSwipe,
  roomToMove,
  sideOfTap,
  swipePage,
  turnPage,
  zoomBy,
  zoomInOrOut,
  zoomTo,
  type ReaderChange,
  type ReaderState,
  type ZoomStart,
} from './reader-state'
import {
  DOUBLE_TAP_MS,
  DOUBLE_TAP_REACH,
  DRAG_FROM,
  FLICK_WINDOW_MS,
  LONG_PRESS_MS,
  SELECT_FROM,
  WHEEL_NOTCH,
  WHEEL_ZOOM,
} from './reader-thresholds'
import type { WordHands } from './use-word-selection'

interface Moment {
  at: Point
  time: number
}

type Gesture =
  | { kind: 'press'; start: Point; byMouse: boolean }
  | { kind: 'move'; last: Point }
  | { kind: 'swipe'; start: Point; trail: Moment[] }
  | { kind: 'select' }
  | { kind: 'pinch'; start: Point; spread: number; begun: ZoomStart }
  | { kind: 'none' }

interface PageGestures {
  stage: RefObject<HTMLDivElement | null>
  state: ReaderState
  change: (change: ReaderChange) => void
  words: Pick<WordHands, 'canSelect' | 'columnAt' | 'under' | 'begin' | 'extend' | 'finish' | 'press'>
  onTap: () => void
}

const LINE_PX = 16

function distance(a: Point, b: Point): number {
  return Math.hypot(a.x - b.x, a.y - b.y)
}

function middle(a: Point, b: Point): Point {
  return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 }
}

/**
 * What a hand does on the pages. A finger turns or moves, and selects words after a rest on one; two
 * fingers zoom. A mouse selects from a word on and moves from anywhere else. The wheel moves a page that is larger
 * than the stage, turns one that is not, and zooms with Ctrl.
 */
export function usePageGestures({ stage, state, change, words, onTap }: PageGestures) {
  const fingers = useRef(new Map<number, Point>())
  const gesture = useRef<Gesture>({ kind: 'none' })
  const lastTap = useRef<Moment | null>(null)
  const tapWait = useRef<ReturnType<typeof setTimeout>>(undefined)
  const [wheelTurns] = useState(() => new WheelTurns())
  /** Where a finger rests that has neither moved nor let go. */
  const [restsAt, setRestsAt] = useState<Point | null>(null)

  const pointAt = (event: { clientX: number; clientY: number }): Point => {
    const box = stage.current?.getBoundingClientRect()

    return { x: event.clientX - (box?.left ?? 0), y: event.clientY - (box?.top ?? 0) }
  }

  useEffect(() => () => clearTimeout(tapWait.current), [])

  /** Selects the word that the finger rests on. Without one the press is over, and is no tap any more. */
  const selectRested = useEffectEvent((at: Point) => {
    gesture.current = { kind: words.begin(at, 'finger') ? 'select' : 'none' }
  })
  useEffect(() => {
    if (!restsAt) return
    const timer = setTimeout(() => selectRested(restsAt), LONG_PRESS_MS)

    return () => clearTimeout(timer)
  }, [restsAt])

  const onWheel = useEffectEvent((event: WheelEvent) => {
    // The browser scrolls the pages that follow each other.
    if (isScrolled(state) && !event.ctrlKey) return
    event.preventDefault()
    const unit = event.deltaMode === WheelEvent.DOM_DELTA_LINE ? LINE_PX : 1
    if (event.ctrlKey) {
      const turned = Math.min(WHEEL_NOTCH, Math.max(-WHEEL_NOTCH, event.deltaY * unit))
      change(zoomBy(Math.exp(-turned * WHEEL_ZOOM), pointAt(event)))
    } else if (canMove(state)) {
      change(movePage({ x: -event.deltaX * unit, y: -event.deltaY * unit }))
    } else {
      const step = wheelTurns.stepOf(event, state.rightToLeft)
      if (step !== null) change(turnPage(step))
    }
  })
  // React listens to the wheel and to touches passively, which could not keep them from the browser.
  useEffect(() => {
    const element = stage.current
    if (!element) return
    const listenToWheel = (event: WheelEvent) => onWheel(event)
    // A finger that lets go of a selection while it moves is no flick, whose end would swallow the next tap.
    // Two fingers enlarge the pages, and the browser would scroll with them where it may.
    const onTouchMove = (event: TouchEvent) => {
      if (gesture.current.kind === 'select' || gesture.current.kind === 'pinch') event.preventDefault()
    }
    const onTouchStart = (event: TouchEvent) => { if (event.touches.length > 1) event.preventDefault() }
    element.addEventListener('touchstart', onTouchStart, { passive: false })
    element.addEventListener('wheel', listenToWheel, { passive: false })
    element.addEventListener('touchmove', onTouchMove, { passive: false })

    return () => {
      element.removeEventListener('wheel', listenToWheel)
      element.removeEventListener('touchmove', onTouchMove)
      element.removeEventListener('touchstart', onTouchStart)
    }
  }, [stage])

  const tap = (at: Point, time: number, byMouse: boolean) => {
    clearTimeout(tapWait.current)
    // What a press opens or ends on the words is no tap for the controls, nor the first one of two.
    if (words.press(at)) {
      lastTap.current = null
      return
    }
    const side = byMouse ? null : sideOfTap(state, at)
    if (side !== null) {
      lastTap.current = null
      change(pressKey(side > 0 ? 'ArrowRight' : 'ArrowLeft'))
      return
    }
    const previous = lastTap.current
    if (previous && time - previous.time < DOUBLE_TAP_MS && distance(previous.at, at) < DOUBLE_TAP_REACH) {
      lastTap.current = null
      const found = words.columnAt(at)
      change(found ? fitColumn(found.page, found.column, at) : zoomInOrOut(at))
      return
    }
    lastTap.current = { at, time }
    if (!byMouse) tapWait.current = setTimeout(onTap, DOUBLE_TAP_MS)
  }

  /** What a press becomes once the hand has moved. A page with nothing left on that side turns under a finger. */
  const dragged = (start: Point, at: Point, byMouse: boolean): Gesture => {
    if (isScrolled(state) && !byMouse) return { kind: 'none' }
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
    setRestsAt(null)
    if (gesture.current.kind === 'select') return
    if (fingers.current.size === 1) {
      const byMouse = event.pointerType === 'mouse'
      gesture.current = { kind: 'press', start: first, byMouse }
      if (!byMouse && words.canSelect) setRestsAt(first)
    } else if (fingers.current.size === 2) {
      gesture.current = {
        kind: 'pinch',
        start: middle(first, second),
        spread: Math.max(1, distance(first, second)),
        begun: { view: state.view, scroll: state.scroll },
      }
    }
  }

  const onPointerMove = (event: PointerEvent<HTMLDivElement>) => {
    const at = pointAt(event)
    if (!fingers.current.has(event.pointerId)) {
      if (event.pointerType === 'mouse') event.currentTarget.dataset.under = words.under(at) ?? ''
      return
    }
    fingers.current.set(event.pointerId, at)
    let current = gesture.current
    if (current.kind === 'press' && current.byMouse && distance(current.start, at) > SELECT_FROM) {
      if (words.begin(current.start, 'mouse')) current = { kind: 'select' }
      gesture.current = current
    }
    if (current.kind === 'press' && distance(current.start, at) > DRAG_FROM) {
      setRestsAt(null)
      current = dragged(current.start, at, current.byMouse)
      gesture.current = current
    }

    if (current.kind === 'select') {
      words.extend(at)
    } else if (current.kind === 'pinch') {
      const [first, second] = fingers.current.values()
      const zoom = current.begun.view.zoom * distance(first, second) / current.spread
      change(zoomTo(zoom, current.start, middle(first, second), current.begun))
    } else if (current.kind === 'move') {
      change(dragPage({ x: at.x - current.last.x, y: at.y - current.last.y }))
      gesture.current = { kind: 'move', last: at }
    } else if (current.kind === 'swipe') {
      const time = event.timeStamp
      const trail = [...current.trail.filter(moment => time - moment.time < FLICK_WINDOW_MS), { at, time }]
      gesture.current = { ...current, trail }
      change(swipePage(at.x - current.start.x))
    }
  }

  const release = (event: PointerEvent<HTMLDivElement>, completed: boolean) => {
    if (!fingers.current.delete(event.pointerId)) return
    setRestsAt(null)
    const done = gesture.current
    if (done.kind === 'select') {
      if (fingers.current.size > 0) return
      words.finish()
    }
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
    // The browser's own menu would come up under the finger that rests.
    onContextMenu: (event: MouseEvent) => { if (fingers.current.size > 0) event.preventDefault() },
  }
}
