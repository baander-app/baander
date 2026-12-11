import { useEffect, useRef } from 'react'
import { PlaybackIntentRefused, requestPlayback, type VideoIntroSeekTarget } from '@/features/session/services/playback-execution'
import { useVideoPresentation } from '../stores/video-presentation-store'
import { activeIntroSegment, type VideoIntroSegment } from './use-video-intro-segments'

interface AutoSkipIntroOptions {
  source: string
  target: VideoIntroSeekTarget | null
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
    target,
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
      !target ||
      !enabled ||
      !playing ||
      !ownsPresentation ||
      pendingSeekPosition !== null ||
      inFlight.current ||
      attempted.current === entry
    ) return
    attempted.current = entry
    inFlight.current = true
    requestPlayback({ action: 'seek-intro', position: segment.end, expected: target })
      .catch((reason: unknown) => {
        if (!(reason instanceof PlaybackIntentRefused)) useVideoPresentation.getState().reportError(reason)
      })
      .finally(() => {
        inFlight.current = false
      })
  }, [entry, enabled, playing, ownsPresentation, pendingSeekPosition, segment, target])
}
