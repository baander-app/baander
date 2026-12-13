import { useCallback, useEffect, useRef } from 'react'
import {
  postActivityVideoProgress,
  type PlaybackViewingContextResource
} from '@/shared/api-client/gen/endpoints'
import { VideoViewingReporter, type ViewingAction } from '../services/video-viewing-reporter'

export function useVideoViewingReporter(
  videoId: string,
  viewing: PlaybackViewingContextResource | undefined,
  ownsPlayback: () => boolean,
  sourceGeneration?: string
) {
  const reporter = useRef<{ source: string; value: VideoViewingReporter } | null>(null)
  const owns = useRef(ownsPlayback)
  useEffect(() => {
    owns.current = ownsPlayback
  }, [ownsPlayback])
  const titleKind = viewing?.titleKind
  const titleId = viewing?.titleId
  const source = JSON.stringify([videoId, titleKind, titleId, sourceGeneration])

  useEffect(() => {
    if (!videoId || !titleKind || !titleId) return
    const origin = { titleKind, titleId, ...(sourceGeneration ? { sourceGeneration } : {}) }
    const current = new VideoViewingReporter(videoId, origin, {
      current: () => owns.current(),
      report: (selectedVideo, body, signal) => postActivityVideoProgress(selectedVideo, body, { signal })
    })
    reporter.current = { source, value: current }
    return () => {
      current.dispose()
      if (reporter.current?.value === current) reporter.current = null
    }
  }, [videoId, titleKind, titleId, sourceGeneration, source])

  const tick = useCallback((position: number, playing: boolean, sourceVideoId: string) => {
    const current = reporter.current
    if (sourceVideoId === videoId && current?.source === source) current.value.tick(position, playing)
  }, [videoId, source])
  const action = useCallback((action: ViewingAction, position: number, sourceVideoId: string) => {
    const current = reporter.current
    if (sourceVideoId === videoId && current?.source === source) current.value.action(action, position)
  }, [videoId, source])
  const flush = useCallback((signal?: AbortSignal) => reporter.current?.value.flush(signal) ?? Promise.resolve(), [])
  return { tick, action, flush }
}
