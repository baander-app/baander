import { useCallback, useEffect, useState } from 'react'
import { requestPlayback, type EpisodeCancellationIntent } from '@/features/session/services/playback-execution'

const STORAGE_KEY = 'baander.cancelled-autoplay-viewing'
const RETRY_MS = 1_000

function readCancellation(): EpisodeCancellationIntent | null {
  try {
    const pending = JSON.parse(window.sessionStorage.getItem(STORAGE_KEY) ?? 'null')
    if (pending?.action === 'cancel-episode-advance' &&
      typeof pending.requestId === 'string' &&
      typeof pending.incarnationId === 'string' &&
      typeof pending.sourceGeneration === 'string' &&
      typeof pending.sourceEpisodeId === 'string' &&
      typeof pending.sourceVideoId === 'string') return pending as EpisodeCancellationIntent
  } catch {
    return null
  }
  return null
}

function storeCancellation(intent: EpisodeCancellationIntent | null) {
  try {
    if (intent) window.sessionStorage.setItem(STORAGE_KEY, JSON.stringify(intent))
    else window.sessionStorage.removeItem(STORAGE_KEY)
  } catch {
    // The in-memory request still retries when storage is unavailable.
  }
}

export function useEpisodeAutoplayCancellation(generation: string | null, cancelled: boolean) {
  const [pending, setPending] = useState(readCancellation)
  useEffect(() => {
    if (!pending || !generation) return
    if (pending.sourceGeneration !== generation || cancelled) {
      storeCancellation(null)
      return
    }

    let active = true
    let timer: ReturnType<typeof setTimeout> | undefined
    const submit = () => {
      requestPlayback(pending).then(() => {
        if (!active) return
        storeCancellation(null)
        setPending(null)
      }, () => {
        if (active) timer = setTimeout(submit, RETRY_MS)
      })
    }
    submit()
    return () => {
      active = false
      clearTimeout(timer)
    }
  }, [generation, cancelled, pending])

  const requestCancellation = useCallback((intent: EpisodeCancellationIntent) => {
    storeCancellation(intent)
    setPending(intent)
  }, [])

  return { locallyCancelled: pending?.sourceGeneration === generation, requestCancellation }
}
