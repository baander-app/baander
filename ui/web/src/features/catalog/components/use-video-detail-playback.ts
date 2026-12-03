import { useEffect, useRef, useState } from 'react'
import { useQueryClient } from '@tanstack/react-query'
import type { PlaybackSnapshotResource } from '@/shared/api-client/gen/endpoints'
import { usePlaybackSession } from '@/features/session/hooks/use-playback-session'
import { PLAYBACK_SESSION_KEY, untilPlaybackRegistrationAnswered } from '@/features/session/services/playback-session-coordinator'
import { requestVideoPlayback } from '../services/video-playback'
import { useVideoPresentationError } from '../hooks/use-video-presentation-error'
import { usePlayAbandonment } from '../hooks/use-play-abandonment'
import { useVideoPresentation } from '../stores/video-presentation-store'

type PlayIntent = Parameters<typeof requestVideoPlayback>[0]

export interface DetailPlaybackOptions extends PlayIntent {
  title: string
  duration: number | null
}

export function useVideoDetailPlayback() {
  const [active, setActive] = useState<DetailPlaybackOptions | null>(null)
  const sequence = useRef(0)
  const pendingLoads = useRef(0)
  const queryClient = useQueryClient()
  const beginPlay = usePlayAbandonment()
  const { snapshot } = usePlaybackSession()
  const error = useVideoPresentationError(snapshot)

  useEffect(() => () => {
    ++sequence.current
  }, [])

  function play(options: DetailPlaybackOptions) {
    const current = ++sequence.current
    if (snapshot) {
      start(options, current, snapshot)
      return
    }
    // Until this page's registration is answered it has no session to tell whether the title is
    // already held, paused or playing on another device, and a load would start it here instead
    // of reopening it. The Play decides once the answer has brought the session.
    untilPlaybackRegistrationAnswered()
      .then(() => {
        if (current !== sequence.current) return
        start(options, current, queryClient.getQueryData<PlaybackSnapshotResource>(PLAYBACK_SESSION_KEY))
      })
      .catch(failure => {
        if (current === sequence.current) useVideoPresentation.getState().reportError(failure)
      })
  }

  function start(options: DetailPlaybackOptions, current: number, session: PlaybackSnapshotResource | undefined) {
    const { titleKind, titleId, videoId } = options
    const media = session?.media
    const activeFile = session && media?.kind === 'video' && media.publicId === videoId
      && (session.observedState === 'playing' || session.observedState === 'paused')
    const startSeconds = activeFile ? session.position : options.startSeconds
    const opened = { ...options, startSeconds }
    if (pendingLoads.current === 0 && activeFile
      && media.viewing?.titleKind === titleKind && media.viewing.titleId === titleId) {
      setActive(opened)
      return
    }

    ++pendingLoads.current
    const pending = beginPlay()
    requestVideoPlayback({ titleKind, titleId, videoId, startSeconds }, { abandon: pending.signal })
      .then(() => {
        if (current === sequence.current) setActive(opened)
      })
      .catch(failure => {
        if (current === sequence.current) useVideoPresentation.getState().reportError(failure)
      })
      .finally(() => {
        --pendingLoads.current
        pending.settle()
      })
  }

  function close() {
    ++sequence.current
    setActive(null)
  }

  return { active, error, play, close }
}
