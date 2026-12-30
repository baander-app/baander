import { useSyncExternalStore } from 'react'

export interface TimeTracker {
  subscribe: (listener: () => void) => () => void
  /** Identical and invalid updates do not notify consumers. */
  update: (time: number) => void
  /** Reads the time outside React, without a render. */
  current: () => number
}

function createTimeTracker(): TimeTracker {
  let currentTime = 0
  const listeners = new Set<() => void>()

  return {
    subscribe: (listener) => {
      listeners.add(listener)
      return () => { listeners.delete(listener) }
    },
    update: (time) => {
      if (!Number.isFinite(time)) return
      const next = Math.max(0, time)
      if (next === currentTime) return
      currentTime = next
      listeners.forEach(listener => listener())
    },
    current: () => currentTime,
  }
}

const songTime = createTimeTracker()

/** Time in the whole book or episode. The song that waits beside it keeps its own. */
export const spokenTime = createTimeTracker()

export const subscribe = songTime.subscribe

/** The sole playback clock of songs. */
export const updateTime = songTime.update

/** Read current time outside React — no re-render. */
export const getCurrentTime = songTime.current

/**
 * React hook for subscribing to high-frequency playback time updates.
 * Isolated from Zustand — only components calling this hook re-render at ~4Hz.
 */
export function useCurrentTime(): number {
  return useSyncExternalStore(songTime.subscribe, songTime.current, () => 0)
}

export function useSpokenTime(): number {
  return useSyncExternalStore(spokenTime.subscribe, spokenTime.current, () => 0)
}
