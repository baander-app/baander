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
  /** The title's artwork, shown while it starts from the beginning: a backdrop or an episode still. */
  artwork?: string | null
  /** Starts at startSeconds even when the session holds the title at another position. */
  exactStart?: true
}

/** Ends the wait of the hook's latest Play unless the player has taken it over. */
function releasePlayWait(playWait: { current: number | null }) {
  if (playWait.current !== null) useVideoPresentation.getState().abandonWaiting(playWait.current)
  playWait.current = null
}

export function useVideoDetailPlayback() {
  const [active, setActive] = useState<DetailPlaybackOptions | null>(null)
  const sequence = useRef(0)
  const pendingLoads = useRef(0)
  // Aborted when the viewer leaves the player: every load started since the last leave gives up.
  const leaving = useRef<AbortController | null>(null)
  // The start time of the wait this hook's latest Play began, until the viewer leaves it.
  const playWait = useRef<number | null>(null)
  const queryClient = useQueryClient()
  const beginPlay = usePlayAbandonment()
  const { snapshot, connected } = usePlaybackSession()
  const error = useVideoPresentationError(snapshot)

  useEffect(() => () => {
    ++sequence.current
    releasePlayWait(playWait)
  }, [])

  function play(options: DetailPlaybackOptions) {
    const current = ++sequence.current
    if (snapshot && connected) {
      start(options, current, snapshot)
      return
    }
    // Until this page's registration is answered it has no session to tell whether the title is
    // already held, paused or playing on another device, and a load would start it here instead
    // of reopening it. After a lost connection the last session may still name this page as the
    // runner of a player it has stopped. The Play decides once the answer has brought the session.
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
    const activeFile = !options.exactStart && session && media?.kind === 'video' && media.publicId === videoId
      && (session.observedState === 'playing' || session.observedState === 'paused')
    const startSeconds = activeFile ? session.position : options.startSeconds
    const opened = { ...options, startSeconds }
    // A session that a closed page left paused has no device: only a load plays it again.
    const held = session?.activeIncarnationId != null || session?.transfer != null
    if (pendingLoads.current === 0 && activeFile && held
      && media.viewing?.titleKind === titleKind && media.viewing.titleId === titleId) {
      setActive(opened)
      return
    }

    ++pendingLoads.current
    const pending = beginPlay()
    const left = (leaving.current ??= new AbortController()).signal
    // The player opens at Play on the start's placeholder; the load's answer can take as long as
    // the server needs to free a video slot and start the stream.
    useVideoPresentation.getState().beginWaiting('start', startSeconds > 0 ? startSeconds : null)
    playWait.current = useVideoPresentation.getState().waiting?.startedAt ?? null
    setActive(opened)
    requestVideoPlayback(
      { titleKind, titleId, videoId, startSeconds },
      { abandon: AbortSignal.any([pending.signal, left]) }
    )
      .catch(failure => {
        if (current !== sequence.current) return
        setActive(null)
        useVideoPresentation.getState().reportError(failure)
      })
      .finally(() => {
        --pendingLoads.current
        pending.settle()
      })
  }

  /**
   * Gives up the Plays that have not started. The player calls it as the viewer closes it, before
   * its stop: the session runs requests in order, so a pending load would hold the stop back.
   */
  function leave() {
    ++sequence.current
    leaving.current?.abort()
    leaving.current = null
    releasePlayWait(playWait)
  }

  function close() {
    leave()
    setActive(null)
  }

  return { active, error, play, leave, close }
}
