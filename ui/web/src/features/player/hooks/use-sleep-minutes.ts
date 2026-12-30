import { useCallback, useSyncExternalStore } from 'react'
import { useSpokenStore } from '../stores/spoken-store'

const LOOK_AGAIN_MS = 5_000

/** The minutes that are left on the sleep timer, or null when it waits for the end of the chapter or is off. */
export function useSleepMinutes(): number | null {
  const endsAt = useSpokenStore(state => state.sleep?.endsAt ?? null)
  const subscribe = useCallback((listener: () => void) => {
    if (endsAt === null) return () => undefined
    const timer = setInterval(listener, LOOK_AGAIN_MS)
    return () => clearInterval(timer)
  }, [endsAt])

  return useSyncExternalStore(subscribe, () => endsAt === null ? null : Math.max(1, Math.ceil((endsAt - Date.now()) / 60_000)))
}
