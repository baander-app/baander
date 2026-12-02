import { useCallback, useEffect, useRef } from 'react'

/** One Play that has not started yet: its signal aborts when the component that asked leaves. */
export interface PendingPlay {
  readonly signal: AbortSignal
  /** Called once the Play started or failed; leaving no longer gives it up. */
  settle(): void
}

/**
 * Gives up each Play a component asked for and that has not started yet once the component
 * unmounts, as when the listener leaves the page: a Play left running would start unseen.
 */
export function usePlayAbandonment(): () => PendingPlay {
  const pending = useRef(new Set<AbortController>())
  useEffect(() => {
    const plays = pending.current
    return () => {
      for (const play of plays) play.abort()
    }
  }, [])

  return useCallback(() => {
    const play = new AbortController()
    pending.current.add(play)
    return { signal: play.signal, settle: () => { pending.current.delete(play) } }
  }, [])
}
