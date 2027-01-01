import { useEffect, useEffectEvent, useRef } from 'react'
import type { QueryClient } from '@tanstack/react-query'
import { usePlaybackSession } from '@/features/session/hooks/use-playback-session'
import { playbackClock } from '@/features/session/services/playback-clock'
import { playbackRate, projectedPosition } from '@/features/session/services/playback-protocol'
import { chapterAt, hasMovedElsewhere } from '@/features/session/services/spoken-item'
import { getGetSpokenItemShowQueryOptions, useGetSpokenItemShow, type SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { endUnsentStart, fallAsleep } from '../services/spoken-controls'
import { spokenTime } from '../stores/player-time-tracker'
import { useSpokenStore } from '../stores/spoken-store'

const TICK_MS = 250

/** A rescan can give a book other files, and what plays now goes on with those that it knows. */
const FRESH_FOR_MS = 5 * 60_000

/** Only an item that could not be read is read again by itself. */
const isMissing = ({ state }: { state: { data: unknown } }) => state.data === undefined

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
  /** Where the other device should be now, by its last report. */
  const expected = useRef<(() => number) | null>(null)
  const { snapshot, endpoint, connected } = usePlaybackSession()
  const itemId = snapshot?.media?.kind === 'spoken' ? snapshot.media.publicId : null
  const { data, isError, refetch } = useGetSpokenItemShow(itemId ?? '', {
    query: { enabled: itemId !== null, staleTime: FRESH_FOR_MS, refetchOnWindowFocus: isMissing, refetchOnReconnect: isMissing },
  })
  const item = itemId === null ? null : data?.data ?? null
  const isToPlay = snapshot?.desiredState === 'playing'
  const playsElsewhere = isToPlay && snapshot.activeIncarnationId !== null && snapshot.activeIncarnationId !== endpoint?.incarnationId
  const kind = snapshot?.media?.kind

  /** An episode whose file the server did not have could not be read. Once it plays, the file is there. */
  const readMissingItem = useEffectEvent(() => {
    if (isError) refetch().catch(() => undefined)
  })

  useEffect(() => {
    if (isToPlay) readMissingItem()
  }, [isToPlay, itemId])

  useEffect(() => {
    if (playsElsewhere) endUnsentStart()
  }, [playsElsewhere, kind])

  useEffect(() => {
    const { show, close } = useSpokenStore.getState()
    if (item === null) close()
    else show(item)
  }, [item])

  useEffect(() => {
    if (!snapshot || item === null || snapshot.activeIncarnationId === endpoint?.incarnationId) {
      expected.current = null
      return
    }
    const destination = snapshot.destinations.find(({ destinationId }) => destinationId === snapshot.activeDestinationId)
    const isPlaying = snapshot.activeIncarnationId !== null && snapshot.observedState === 'playing'
    const { observe, isPlaying: wasPlaying, renewSleep, setSleep } = useSpokenStore.getState()
    observe({
      isPlaying,
      status: 'ready',
      rate: playbackRate(snapshot),
      ...(isPlaying || wasPlaying ? { heardAt: playbackClock.read().milliseconds } : {}),
    })
    const observedAt = performance.now()
    const position = () => Math.min(projectedPosition(snapshot, performance.now() - observedAt), item.duration)
    const before = expected.current?.()
    expected.current = position
    spokenTime.update(snapshot.position)
    if (before !== undefined && hasMovedElsewhere(before, snapshot.position)) renewSleep(chapterAt(item, snapshot.position).end)
    if (!isPlaying) {
      // The item came to its end, and the timer for the end of its last chapter with it.
      if (wasPlaying && snapshot.observedState === 'stopped') setSleep(null)
      return
    }
    if (!connected || destination?.available === false) return
    const tick = () => {
      const time = position()
      const chapterEnd = useSpokenStore.getState().sleep?.chapterEnd ?? null
      spokenTime.update(time)
      if (chapterEnd === null || time < chapterEnd || chapterEnd >= item.duration) return
      clearInterval(timer)
      fallAsleep()
    }
    const timer = setInterval(tick, TICK_MS)
    tick()

    return () => clearInterval(timer)
  }, [connected, endpoint?.incarnationId, item, snapshot])
}
