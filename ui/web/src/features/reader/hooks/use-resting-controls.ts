import { useCallback, useEffect, useRef, useState, type PointerEvent } from 'react'
import { PointerWay, sideNear, type Side } from '../lib/pointer-way'
import { HIDE_CONTROLS_AFTER_MS } from '../lib/thresholds'

/** The attribute of the element around the controls. */
export const CONTROLS = { 'data-controls': '' }

/** Hides the controls after a while without input. They stay while one of them has the focus or the mouse on it. */
export function useRestingControls() {
  const [hidden, setHidden] = useState(false)
  const [near, setNear] = useState<Side | null>(null)
  const focused = useRef(false)
  /** Kept as the element, because one that goes away under a mouse that stands still tells nobody. */
  const belowMouse = useRef<Element | null>(null)
  const [way] = useState(() => new PointerWay())
  const timer = useRef<ReturnType<typeof setTimeout>>(undefined)

  const waitToRest = useCallback(() => {
    clearTimeout(timer.current)
    timer.current = setTimeout(function rest() {
      if (focused.current || belowMouse.current?.isConnected) timer.current = setTimeout(rest, HIDE_CONTROLS_AFTER_MS)
      else setHidden(true)
    }, HIDE_CONTROLS_AFTER_MS)
  }, [])

  const wake = useCallback(() => {
    setHidden(false)
    waitToRest()
  }, [waitToRest])

  const hide = useCallback(() => {
    clearTimeout(timer.current)
    setHidden(true)
  }, [])

  const onControlFocus = useCallback((inside: boolean) => {
    focused.current = inside
    wake()
  }, [wake])

  const mouseIsOver = (control: Element | null) => {
    const hasLeft = belowMouse.current !== null && control === null
    belowMouse.current = control
    if (hasLeft && !hidden) waitToRest()
  }

  /** What the element with the pages listens to. */
  const pointer = {
    onPointerMove: ({ pointerType, target, currentTarget, clientX, clientY, timeStamp }: PointerEvent) => {
      if (pointerType !== 'mouse') return
      const { left, top, width, height } = currentTarget.getBoundingClientRect()
      const point = { x: clientX - left, y: clientY - top }
      setNear(sideNear(point, width))
      mouseIsOver(target instanceof Element && target.closest('[data-controls]') ? target : null)
      if (way.move(point, height, timeStamp)) wake()
    },
    onPointerLeave: () => {
      way.leave()
      setNear(null)
      mouseIsOver(null)
    },
  }

  useEffect(() => {
    waitToRest()

    return () => clearTimeout(timer.current)
  }, [waitToRest])

  const toggle = () => {
    if (hidden) wake()
    else hide()
  }

  return { hidden, near: hidden ? null : near, wake, hide, toggle, onControlFocus, pointer }
}
