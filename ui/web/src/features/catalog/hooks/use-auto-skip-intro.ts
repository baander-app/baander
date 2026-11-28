import { useEffect, useRef } from 'react'
import { requestPlayback } from '@/features/session/services/playback-execution'
import { useVideoPresentation } from '../stores/video-presentation-store'
import { activeIntroSegment, type VideoIntroSegment } from './use-video-intro-segments'

interface AutoSkipIntroOptions {
  source: string
  segments: VideoIntroSegment[] | undefined
  position: number
  duration: number
  pendingSeekPosition: number | null
  enabled: boolean
  playing: boolean
  ownsPresentation: boolean
}

export function useAutoSkipIntro(options: AutoSkipIntroOptions) {
  const {
    source,
    segments,
    position,
    duration,
    pendingSeekPosition,
    enabled,
    playing,
    ownsPresentation
  } = options
  const segment = activeIntroSegment(segments, position, duration)
  const entry = segment
    ? `${source}:${segment.episodePublicId}:${segment.start}:${segment.end}`
    : null
  const attempted = useRef<string | null>(null)
  const inFlight = useRef(false)

  useEffect(() => {
    if (attempted.current !== entry) attempted.current = null
    if (
      !entry ||
      !segment ||
      !enabled ||
      !playing ||
      !ownsPresentation ||
      pendingSeekPosition !== null ||
      inFlight.current ||
      attempted.current === entry
    ) return
    attempted.current = entry
    inFlight.current = true
    requestPlayback({ action: 'seek', position: segment.end })
      .catch(useVideoPresentation.getState().reportError)
      .finally(() => {
        inFlight.current = false
      })
  }, [entry, enabled, playing, ownsPresentation, pendingSeekPosition, segment])
}
