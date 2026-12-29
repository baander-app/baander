import { useCallback, useEffect, useRef, useState } from 'react'
import { HIDE_CONTROLS_AFTER_MS } from './reader-thresholds'

/** Hides the controls after a while without input. They stay while one of them has the focus. */
export function useRestingControls() {
  const [hidden, setHidden] = useState(false)
  const focused = useRef(false)
  const timer = useRef<ReturnType<typeof setTimeout>>(undefined)

  const waitToRest = useCallback(() => {
    clearTimeout(timer.current)
    if (!focused.current) timer.current = setTimeout(() => setHidden(true), HIDE_CONTROLS_AFTER_MS)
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

  useEffect(() => {
    waitToRest()

    return () => clearTimeout(timer.current)
  }, [waitToRest])

  return { hidden, wake, hide, onControlFocus }
}
