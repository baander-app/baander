import { useEffect } from 'react'
import type { QueryClient } from '@tanstack/react-query'
import { usePlaybackSession } from '@/features/session/hooks/use-playback-session'
import { playbackClock } from '@/features/session/services/playback-clock'
import { playbackRate, projectedPosition } from '@/features/session/services/playback-protocol'
import { chapterAt } from '@/features/session/services/spoken-item'
import { getGetSpokenItemShowQueryOptions, useGetSpokenItemShow, type SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { fallAsleep } from '../services/spoken-controls'
import { spokenTime } from '../stores/player-time-tracker'
import { useSpokenStore } from '../stores/spoken-store'

const TICK_MS = 250

/** A rescan can give a book other files, and what plays now goes on with those that it knows. */
const FRESH_FOR_MS = 5 * 60_000

/** The files and chapters of an item, for the player that is to open it. */
export async function loadSpokenItem(client: QueryClient, itemId: string, signal: AbortSignal): Promise<SpokenItemResource> {
  signal.throwIfAborted()
  const { data } = await client.fetchQuery(getGetSpokenItemShowQueryOptions(itemId, { query: { staleTime: FRESH_FOR_MS } }))
  if (!data) throw new Error('This book or episode could not be loaded.')

  return data
}

/**
 * Shows the book or episode that the playback session holds. The tab that plays it tells the time
 * itself; for another device it is counted on from the last report, at the rate it plays at.
 */
export function useSpokenSession(): void {
  const { snapshot, endpoint, connected } = usePlaybackSession()
  const itemId = snapshot?.media?.kind === 'spoken' ? snapshot.media.publicId : null
  const { data } = useGetSpokenItemShow(itemId ?? '', { query: { enabled: itemId !== null, staleTime: FRESH_FOR_MS } })
  const item = itemId === null ? null : data?.data ?? null

  useEffect(() => {
    const { show, close } = useSpokenStore.getState()
    if (item === null) close()
    else show(item)
  }, [item])

  useEffect(() => {
    if (!snapshot || item === null || snapshot.activeIncarnationId === endpoint?.incarnationId) return
    const destination = snapshot.destinations.find(({ destinationId }) => destinationId === snapshot.activeDestinationId)
    const isPlaying = snapshot.activeIncarnationId !== null && snapshot.observedState === 'playing'
    const { observe, isPlaying: wasPlaying } = useSpokenStore.getState()
    observe({
      isPlaying,
      status: 'ready',
      rate: playbackRate(snapshot),
      ...(isPlaying || wasPlaying ? { heardAt: playbackClock.read().milliseconds } : {}),
    })
    let time = snapshot.position
    spokenTime.update(time)
    if (!isPlaying || !connected || destination?.available === false) return
    const observedAt = performance.now()
    const timer = setInterval(() => {
      const { sleep } = useSpokenStore.getState()
      const { end } = chapterAt(item, time)
      time = Math.min(projectedPosition(snapshot, performance.now() - observedAt), item.duration)
      spokenTime.update(time)
      if (sleep?.choice === 'chapter' && time >= end && end < item.duration) {
        clearInterval(timer)
        fallAsleep()
      }
    }, TICK_MS)

    return () => clearInterval(timer)
  }, [connected, endpoint?.incarnationId, item, snapshot])
}
