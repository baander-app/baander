import { useEffect, useEffectEvent } from 'react'
import { STAYS_AFTER_MS } from '../lib/thresholds'

/**
 * Tells when what is in sight has been there for `STAYS_AFTER_MS`, counted only while the tab is visible.
 *
 * @param sight another value for anything else that comes into sight, or null where staying means nothing
 */
export function useTimeInSight(sight: number | null, onStayed: () => void): void {
  const stayed = useEffectEvent(onStayed)

  useEffect(() => {
    if (sight === null) return
    let left = STAYS_AFTER_MS
    let since = 0
    let timer: ReturnType<typeof setTimeout> | undefined
    const pause = () => {
      if (timer === undefined) return
      clearTimeout(timer)
      timer = undefined
      left -= performance.now() - since
    }
    const count = () => {
      pause()
      if (document.visibilityState === 'hidden') return
      since = performance.now()
      timer = setTimeout(() => {
        document.removeEventListener('visibilitychange', count)
        stayed()
      }, left)
    }
    document.addEventListener('visibilitychange', count)
    count()

    return () => {
      document.removeEventListener('visibilitychange', count)
      clearTimeout(timer)
    }
  }, [sight])
}
