import { useEffect, useState } from 'react'
import { activePartySocket } from '../services/party-socket'

const TICK_MS = 250

/** The server instant now, from the party clock's estimate; the local clock until it has one. */
function serverNow(): number {
  return activePartySocket()?.clock.serverNow() ?? Date.now()
}

function secondsBetween(now: number, target: number): number {
  return Math.max(0, Math.ceil((target - now) / 1000))
}

/** Whole seconds from now until a server instant, counting down; null without an instant. */
export function useSecondsUntil(instant: string | null): number | null {
  const [now, setNow] = useState(serverNow)

  useEffect(() => {
    if (instant === null) {
      return undefined
    }
    const target = Date.parse(instant)
    // Keeping the earlier reading while the whole second is unchanged spares a render per tick.
    const tick = () => {
      const next = serverNow()
      setNow(previous => secondsBetween(previous, target) === secondsBetween(next, target) ? previous : next)
    }
    // The clock read at mount can be long past by the time an instant arrives.
    const first = window.setTimeout(tick, 0)
    const timer = window.setInterval(tick, TICK_MS)
    return () => {
      window.clearTimeout(first)
      window.clearInterval(timer)
    }
  }, [instant])

  if (instant === null) {
    return null
  }
  const target = Date.parse(instant)
  if (!Number.isFinite(target)) {
    return null
  }
  return secondsBetween(now, target)
}
