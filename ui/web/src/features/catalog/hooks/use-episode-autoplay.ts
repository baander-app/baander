import { useCallback, useEffect, useReducer, useRef } from 'react'
import { EpisodeAdvanceSuperseded, requestPlayback, type EpisodeAdvanceIntent } from '@/features/session/services/playback-execution'
import { EpisodeCountdown, type EpisodeAdvanceOffer } from '../services/episode-countdown'
import { useVideoPresentation } from '../stores/video-presentation-store'
import { useEpisodeAutoplayCancellation } from './use-episode-autoplay-cancellation'

interface AutoplayInput {
  generation: string | null
  incarnationId: string | null
  enabled: boolean
  ownsPresentation: boolean
  cancelled: boolean
  playing: boolean
  ended: boolean
  seeking: boolean
  eligible: boolean
  fileHash: string | undefined
  offer: EpisodeAdvanceOffer | null
}

export function useEpisodeAutoplay(input: AutoplayInput) {
  const [attempt, retry] = useReducer((value: number) => value + 1, 0)
  const model = useRef<EpisodeCountdown | null>(null)
  const cancelCurrent = useRef<(() => void) | null>(null)
  const cancel = useCallback(() => cancelCurrent.current?.(), [])
  const { generation, incarnationId, enabled, ownsPresentation, cancelled, playing, ended, seeking, eligible, fileHash, offer } = input
  const { locallyCancelled, requestCancellation } = useEpisodeAutoplayCancellation(generation, cancelled)
  const sourceEpisodeId = offer?.sourceEpisodeId
  const sourceVideoId = offer?.sourceVideoId
  const targetEpisodeId = offer?.targetEpisodeId
  const targetVideoId = offer?.targetVideoId
  const title = offer?.title

  useEffect(() => {
    const presentation = useVideoPresentation.getState()
    const countdown = model.current ??= new EpisodeCountdown()
    const candidate = sourceEpisodeId && sourceVideoId && targetEpisodeId && targetVideoId && title !== undefined
      ? { sourceEpisodeId, sourceVideoId, targetEpisodeId, targetVideoId, title }
      : null
    let timer: ReturnType<typeof setTimeout> | undefined
    let current = true
    cancelCurrent.current = null

    const update = () => {
      const seconds = countdown.update({
        generation,
        available: enabled,
        active: ownsPresentation,
        cancelled: cancelled || locallyCancelled,
        playing,
        ended,
        seeking,
        eligible,
        fileHash,
        offer: candidate
      }, performance.now())

      if (seconds === null || !candidate || !generation || !incarnationId) {
        cancelCurrent.current = null
        if (useVideoPresentation.getState().episodeCountdown) presentation.publish({ episodeCountdown: null })
        return
      }

      const source = {
        incarnationId,
        sourceGeneration: generation,
        sourceEpisodeId: candidate.sourceEpisodeId,
        sourceVideoId: candidate.sourceVideoId
      }
      const submit = (intent: EpisodeAdvanceIntent) => {
        requestPlayback(intent).catch(error => {
          if (error instanceof EpisodeAdvanceSuperseded) {
            if (countdown.releaseSuperseded(generation)) retry()
          } else if (current) {
            presentation.reportError(error)
          }
        })
      }

      if (seconds === 0 && (playing || ended) && !seeking) {
        cancelCurrent.current = null
        countdown.commit()
        presentation.publish({ episodeCountdown: null })
        submit({
          ...source,
          requestId: crypto.randomUUID(),
          action: 'advance-episode',
          targetEpisodeId: candidate.targetEpisodeId,
          targetVideoId: candidate.targetVideoId,
          naturalEnd: ended
        })
        return
      }

      cancelCurrent.current = () => {
        cancelCurrent.current = null
        countdown.commit()
        clearTimeout(timer)
        presentation.publish({ episodeCountdown: null })
        requestCancellation({ ...source, requestId: crypto.randomUUID(), action: 'cancel-episode-advance' })
      }
      const visibleSeconds = Math.max(1, seconds)
      const prior = useVideoPresentation.getState().episodeCountdown
      if (prior?.generation !== generation || prior.title !== candidate.title || prior.seconds !== visibleSeconds) {
        presentation.publish({ episodeCountdown: { generation, title: candidate.title, seconds: visibleSeconds, cancel } })
      }
      if ((playing || ended) && !seeking) timer = setTimeout(update, 250)
    }

    update()
    return () => {
      current = false
      clearTimeout(timer)
    }
  }, [generation, incarnationId, enabled, ownsPresentation, cancelled, playing, ended, seeking, eligible, fileHash, sourceEpisodeId, sourceVideoId, targetEpisodeId, targetVideoId, title, cancel, attempt, locallyCancelled, requestCancellation])

  useEffect(() => () => {
    cancelCurrent.current = null
    useVideoPresentation.getState().publish({ episodeCountdown: null })
  }, [])
}
