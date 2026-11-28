import { useCallback, useEffect, useRef } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import {
  getGetPartySessionIndexQueryKey,
  getPartySessionIndex,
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
  const client = useQueryClient()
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
      isWatching: async (selectedVideo, signal) => {
        const response = await client.fetchQuery({
          queryKey: getGetPartySessionIndexQueryKey(),
          queryFn: ({ signal: querySignal }) => getPartySessionIndex({
            signal: AbortSignal.any([signal, querySignal])
          }),
          staleTime: 0,
          retry: false
        })
        if (!Array.isArray(response.data)) {
          throw new Error('Party membership could not be checked.')
        }
        return response.data.some(party => party.isActive && party.videoId === selectedVideo)
      },
      report: (selectedVideo, body, signal) => postActivityVideoProgress(selectedVideo, body, { signal })
    })
    reporter.current = { source, value: current }
    return () => {
      current.dispose()
      if (reporter.current?.value === current) reporter.current = null
    }
  }, [client, videoId, titleKind, titleId, sourceGeneration, source])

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
