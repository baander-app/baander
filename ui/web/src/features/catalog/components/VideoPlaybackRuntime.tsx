import { useCallback, useEffect, useRef, useState } from 'react'
import { useGetPartySessionIndex, type PlaybackCommandResource } from '@/shared/api-client/gen/endpoints'
import {
  registerPlaybackAdapter,
  requestPlayback,
  type PlaybackExecutionAdapter,
  type PlaybackObservation
} from '@/features/session/services/playback-execution'
import { usePlaybackSession } from '@/features/session/hooks/use-playback-session'
import { useUserSetting } from '@/features/settings/hooks/use-user-settings'
import { AUTO_SKIP_INTRO_KEY } from '@/features/settings/auto-skip-intro'
import { EPISODE_AUTOPLAY_KEY } from '@/features/settings/episode-autoplay'
import { useEpisodeAutoplay } from '../hooks/use-episode-autoplay'
import { episodeAutoplayOffer, useEpisodeSuccessor } from '../hooks/use-episode-successor'
import { useVideoIntroSegments } from '../hooks/use-video-intro-segments'
import { useAutoSkipIntro } from '../hooks/use-auto-skip-intro'
import { useBaanderPlayer } from '../hooks/useBaanderPlayer'
import type { PlaybackWaitingPort } from '../hooks/playback-waiting'
import { useVideoViewingReporter } from '../hooks/use-video-viewing-reporter'
import { initialVideoSettings } from '../hooks/video-presentation'
import { useVideoPresentation } from '../stores/video-presentation-store'
import { EpisodeAutoplayNotice } from './EpisodeAutoplayNotice'

// The player keeps its wait for the picture in the presentation store, where the screen reads it.
const presentationWaiting: PlaybackWaitingPort = {
  read: () => useVideoPresentation.getState().waiting,
  update: (transition) => useVideoPresentation.getState().updateWaiting(transition)
}

export function VideoPlaybackRuntime() {
  const videoId = useVideoPresentation((state) => state.videoId)
  const viewing = useVideoPresentation((state) => state.viewing)
  const [endedGeneration, setEndedGeneration] = useState<string | null>(null)
  const [playingVideo, setPlayingVideo] = useState<string | null>(null)
  const [host] = useState(() => document.createElement('div'))
  const containerRef = useRef(host)
  const parkingRef = useRef<HTMLDivElement>(null)
  const mountedVideo = useRef('')
  const resolvedSubtitle = useRef<{ videoId: string; key: string } | null>(null)
  const syncingSubtitle = useRef(false)
  const internalAdvance = useRef<{ generation: string; revision: number } | null>(null)
  const { snapshot, endpoint, connected } = usePlaybackSession()
  const session = useRef({ snapshot, endpoint })
  useEffect(() => {
    session.current = { snapshot, endpoint }
  }, [snapshot, endpoint])
  // A video that plays to its end stops by itself. The playback session knows a runner stopped
  // playing only from a command that runner acknowledged, so the runner asks for the pause it has
  // already carried out. Without it the session stays "playing" on a paused runner, and once the
  // tab has gone no other destination may take the session over.
  const pauseSessionAtEnd = useCallback(() => {
    const { snapshot: current, endpoint: local } = session.current
    if (
      !local ||
      !current ||
      current.activeIncarnationId !== local.incarnationId ||
      current.transfer ||
      current.media?.kind !== 'video' ||
      current.media.publicId !== mountedVideo.current ||
      current.desiredState !== 'playing'
    )
      return
    const generation = current.viewing?.generation ?? null
    setEndedGeneration(generation)
    requestPlayback({
      action: 'pause-video-at-end',
      incarnationId: local.incarnationId,
      videoId: current.media.publicId,
      viewing: current.media.viewing ?? null,
      generation
    }).catch(
      useVideoPresentation.getState().reportError
    )
  }, [])
  const canControlPresentation = useCallback(() => {
    const { snapshot: current, endpoint: local } = session.current
    return Boolean(
      current &&
      local &&
      !current.transfer &&
      current.activeIncarnationId === local.incarnationId &&
      current.media?.kind === 'video' &&
      current.media.publicId === mountedVideo.current
    )
  }, [])
  const selectSessionSubtitle = useCallback((id: string, persistSubtitlePreference = true, subtitleOffsetMs?: number) => {
    const { snapshot: current, endpoint: local } = session.current
    if (!current || !local || current.transfer || current.activeIncarnationId !== local.incarnationId ||
      current.media?.kind !== 'video' || current.media.publicId !== mountedVideo.current) {
      return persistSubtitlePreference
        ? Promise.reject(new Error('The video subtitle target has changed.'))
        : Promise.resolve()
    }
    return requestPlayback({
      action: 'subtitle',
      media: { ...current.media, selectedSubtitleKey: id, selectedSubtitleRevision: undefined, subtitleOffsetMs: subtitleOffsetMs ?? current.media.subtitleOffsetMs ?? 0 },
      persistSubtitlePreference,
      expected: { videoId: current.media.publicId, viewing: current.media.viewing ?? null,
        destinationId: current.activeDestinationId, incarnationId: local.incarnationId }
    })
  }, [])
  const titleKind = viewing?.titleKind
  const titleId = viewing?.titleId
  const canRecordViewing = useCallback(() => {
    const { snapshot: current, endpoint: local } = session.current
    const media = current?.media
    return Boolean(
      current &&
      local &&
      !current.transfer &&
      !internalAdvance.current &&
      current.activeIncarnationId === local.incarnationId &&
      mountedVideo.current === videoId &&
      (!current.viewing || (media?.kind === 'video' && media.publicId === videoId
        && media.viewing?.titleKind === titleKind
        && media.viewing?.titleId === titleId))
    )
  }, [videoId, titleKind, titleId])
  const media = snapshot?.media
  const generation = media?.kind === 'video' && media.publicId === videoId &&
    media.viewing?.titleKind === viewing?.titleKind && media.viewing?.titleId === viewing?.titleId
    ? (snapshot?.viewing?.generation ?? undefined)
    : undefined
  const reports = useVideoViewingReporter(videoId, viewing ?? undefined, canRecordViewing, generation)
  const flushViewing = reports.flush
  const tickViewing = reports.tick
  const reportViewingTick = useCallback((position: number, playing: boolean, sourceVideoId: string) => {
    tickViewing(position, playing, sourceVideoId)
    if (sourceVideoId === videoId) setPlayingVideo(playing ? sourceVideoId : null)
  }, [tickViewing, videoId])
  const player = useBaanderPlayer({
    videoId,
    episodeId: viewing?.titleKind === 'episode' ? viewing.titleId : undefined,
    containerRef,
    coordinated: true,
    onCompleted: pauseSessionAtEnd,
    onViewingTick: reportViewingTick,
    onViewingAction: reports.action,
    canControlPresentation,
    waiting: presentationWaiting,
    onSubtitleSelection: (id, persist) => {
      if (!persist) resolvedSubtitle.current = { videoId, key: id }
      selectSessionSubtitle(id, persist).catch(useVideoPresentation.getState().reportError)
    }
  })
  const { execution, presentationCommands, selectSubtitle } = player
  useEffect(() => {
    const resolved = resolvedSubtitle.current
    if (!resolved || resolved.videoId !== videoId || syncingSubtitle.current || !snapshot || !endpoint ||
      snapshot.transfer || snapshot.activeIncarnationId !== endpoint.incarnationId ||
      snapshot.media?.kind !== 'video' || snapshot.media.publicId !== videoId ||
      snapshot.media.selectedSubtitleKey !== undefined && snapshot.media.selectedSubtitleKey !== null) return
    syncingSubtitle.current = true
    selectSessionSubtitle(resolved.key, false)
      .catch(useVideoPresentation.getState().reportError)
      .finally(() => { syncingSubtitle.current = false })
  }, [snapshot, endpoint, videoId, selectSessionSubtitle])
  const episodeId = viewing?.titleKind === 'episode' ? viewing.titleId : undefined
  const intros = useVideoIntroSegments(videoId, episodeId)
  const autoSkip = useUserSetting(AUTO_SKIP_INTRO_KEY)
  useAutoSkipIntro({
    source: `${videoId}:${episodeId ?? ''}`,
    target: snapshot ? {
      videoId,
      viewing,
      destinationId: snapshot.activeDestinationId,
      incarnationId: snapshot.activeIncarnationId
    } : null,
    segments: intros.data,
    position: player.currentTime,
    duration: player.duration,
    pendingSeekPosition: player.pendingSeekPosition,
    enabled: !autoSkip.isError && !autoSkip.isPending && autoSkip.data?.value === true,
    playing: playingVideo === videoId,
    ownsPresentation: Boolean(
      snapshot &&
      endpoint &&
      !snapshot.transfer &&
      snapshot.activeIncarnationId === endpoint.incarnationId &&
      snapshot.media?.kind === 'video' &&
      snapshot.media.publicId === videoId
    )
  })

  const ownsEpisode = Boolean(connected && generation && episodeId && endpoint &&
    snapshot && !snapshot.transfer && snapshot.activeIncarnationId === endpoint.incarnationId)
  const autoplay = useUserSetting(EPISODE_AUTOPLAY_KEY)
  const autoplayEnabled = !autoplay.isError && !autoplay.isPending && autoplay.data?.value === true
  const queryEnabled = ownsEpisode && autoplayEnabled
  const successor = useEpisodeSuccessor(videoId, episodeId, queryEnabled)
  const party = useGetPartySessionIndex({
    query: {
      enabled: queryEnabled,
      select: (response) => response.data?.some(session => session.isActive && session.videoId === videoId)
    }
  })
  const candidate = successor.isError || party.isError || party.data !== false ? undefined : successor.data
  const ended = generation !== undefined && endedGeneration === generation && player.state === 'ended'
  const creditStart = candidate?.creditsStartSeconds
  const inCredits = typeof creditStart === 'number' && Number.isFinite(creditStart) && creditStart >= 0 &&
    creditStart < player.duration && player.currentTime >= creditStart
  const seeking = player.pendingSeekPosition !== null
  const playing = playingVideo === videoId && snapshot?.desiredState === 'playing'

  useEpisodeAutoplay({
    generation: snapshot?.viewing?.generation ?? null,
    incarnationId: endpoint?.incarnationId ?? null,
    enabled: autoplayEnabled,
    ownsPresentation: ownsEpisode && snapshot?.desiredState !== 'stopped',
    cancelled: snapshot?.viewing?.cancelled === true,
    playing,
    ended,
    seeking,
    eligible: ended || inCredits,
    fileHash: candidate?.fileHash,
    offer: episodeAutoplayOffer(candidate, episodeId, videoId, ended)
  })

  useEffect(() => {
    const transition = internalAdvance.current
    if (!transition || !snapshot) return
    if (snapshot.viewing?.previousGeneration === transition.generation && media?.kind === 'video' && media.publicId === videoId) {
      useVideoPresentation.getState().select(videoId, media.viewing)
      internalAdvance.current = null
    } else if (snapshot.viewing?.generation !== transition.generation || snapshot.revision > transition.revision ||
      snapshot.activeIncarnationId !== endpoint?.incarnationId) {
      internalAdvance.current = null
    }
  }, [endpoint?.incarnationId, media, snapshot, videoId])

  useEffect(() => {
    mountedVideo.current = videoId
    return () => {
      mountedVideo.current = ''
    }
  }, [videoId])

  useEffect(() => {
    const parking = parkingRef.current
    parking?.appendChild(host)
    useVideoPresentation.getState().publish({ host })
    return () => {
      useVideoPresentation.getState().publish({ host: null })
      useVideoPresentation.getState().select('')
      host.remove()
    }
  }, [host])

  useEffect(() => {
    useVideoPresentation.getState().publish({
      ...(player.settings ?? initialVideoSettings()),
      duration: player.duration,
      currentTime: player.currentTime,
      pendingSeekPosition: player.pendingSeekPosition,
      state: player.state,
      error: player.error
    })
  }, [
    player.duration,
    player.currentTime,
    player.pendingSeekPosition,
    player.state,
    player.error,
    player.settings
  ])

  useEffect(() => {
    const ownsPresentation = () => {
      const { snapshot: current, endpoint: local } = session.current
      return Boolean(
        videoId &&
        current &&
        local &&
        !current.transfer &&
        current.activeIncarnationId === local.incarnationId &&
        current.media?.kind === 'video' &&
        current.media.publicId === videoId &&
        useVideoPresentation.getState().videoId === videoId
      )
    }
    const currentCommands = () => {
      if (!ownsPresentation()) {
        throw new Error(
          'Presentation controls are available only on the local video destination.'
        )
      }
      return presentationCommands
    }
    const commands =
      presentationCommands && ownsPresentation()
        ? {
            setQuality: async (id: string) => {
              await currentCommands().setQuality(id)
              if (!ownsPresentation()) {
                throw new DOMException(
                  'Video presentation was replaced.',
                  'AbortError'
                )
              }
            },
            setSubtitle: (
              id: Parameters<typeof presentationCommands.setSubtitle>[0]
            ) => {
              currentCommands()
              selectSessionSubtitle(id).catch(useVideoPresentation.getState().reportError)
            },
            setSubtitleAppearance: (size: 'small' | 'normal' | 'large', background: boolean) =>
              currentCommands().setSubtitleAppearance?.(size, background),
            setSubtitleOffset: (ms: number) => {
              currentCommands()
              const key = session.current.snapshot?.media?.selectedSubtitleKey ?? player.settings?.subtitle ?? 'off'
              selectSessionSubtitle(key, false, ms).catch(useVideoPresentation.getState().reportError)
            },
            setAudio: async (index: number | null, offsetMs: number) => {
              await currentCommands().setAudio(index, offsetMs)
              if (!ownsPresentation()) {
                throw new DOMException(
                  'Video presentation was replaced.',
                  'AbortError'
                )
              }
            }
          }
        : null
    useVideoPresentation
      .getState()
      .publish({ commands, controlsAvailable: commands !== null })
    return () => {
      if (useVideoPresentation.getState().commands === commands) {
        useVideoPresentation
          .getState()
          .publish({ commands: null, controlsAvailable: false })
      }
    }
  }, [videoId, snapshot, endpoint, presentationCommands, selectSessionSubtitle, player.settings?.subtitle])

  useEffect(() => {
    let stoppedObservation: PlaybackObservation | null = null
    // A volume set while no video is mounted has no element to hold it; the next mount takes it.
    let volumeForNextMount: number | null = null
    const prepare = async (
      payload: PlaybackCommandResource['payload'],
      signal: AbortSignal
    ) => {
      signal.throwIfAborted()
      if (payload.media?.kind !== 'video')
        throw new Error('A video selection is required.')
      const next = payload.media.publicId
      if (mountedVideo.current) {
        await execution.quiesce(signal)
        await flushViewing(signal)
        signal.throwIfAborted()
      }
      stoppedObservation = null
      useVideoPresentation.getState().select(next, payload.media.viewing)
      while (mountedVideo.current !== next) {
        signal.throwIfAborted()
        await new Promise<void>((resolve) => window.setTimeout(resolve, 20))
      }
      // The player decides how to reach the cursor: a newer target supersedes a restore it is still
      // waiting for, and playing from the source end starts again at zero.
      if (payload.media.selectedSubtitleKey !== undefined && payload.media.selectedSubtitleKey !== null) {
        await selectSubtitle(payload.media.selectedSubtitleKey, false, payload.subtitleRendererSupported, payload.media.subtitleOffsetMs ?? 0, signal, payload.media.selectedSubtitleRevision ?? undefined)
        signal.throwIfAborted()
      }
      await execution.prepare(
        payload.position,
        payload.desiredState === 'playing',
        signal
      )
      if (volumeForNextMount !== null) {
        await execution.execute('volume', volumeForNextMount, signal)
        volumeForNextMount = null
      }
    }
    // A stopped player has closed its video. A volume change is no reason to open it again: that
    // would mount and prepare a movie nobody asked to see, and the player would stop reporting
    // itself stopped.
    const setStoppedVolume = (
      stopped: PlaybackObservation,
      volume: number | null | undefined
    ) => {
      if (
        volume == null ||
        !Number.isFinite(volume) ||
        volume < 0 ||
        volume > 1
      )
        throw new Error('Video volume is invalid.')
      volumeForNextMount = volume
      stoppedObservation = { ...stopped, volume }
      return stoppedObservation
    }
    const close = async (
      signal: AbortSignal,
      end: (signal: AbortSignal) => Promise<PlaybackObservation>
    ) => {
      signal.throwIfAborted()
      if (stoppedObservation) return stoppedObservation
      const observed = await end(signal)
      await flushViewing(signal)
      signal.throwIfAborted()
      useVideoPresentation.getState().select('')
      stoppedObservation = observed
      return observed
    }
    const stop = (signal: AbortSignal) =>
      close(signal, (current) => execution.execute('stop', undefined, current))
    const adapter: PlaybackExecutionAdapter = {
      kind: 'video',
      supportsVolume: true,
      supportsSubtitles: true,
      prepare,
      localRecovery: execution.localRecovery,
      observe: () => stoppedObservation ?? execution.observe(),
      quiesce: async (signal) => {
        signal.throwIfAborted()
        return stoppedObservation ?? execution.quiesce(signal)
      },
      release: (signal) => close(signal, execution.release),
      execute: async (command, signal) => {
        const { type, payload } = command
        if (type === 'subtitle') {
          if (payload.media?.kind !== 'video' || payload.media.publicId !== mountedVideo.current ||
            !payload.media.selectedSubtitleKey) throw new Error('The video subtitle target has changed.')
          await selectSubtitle(payload.media.selectedSubtitleKey, payload.persistSubtitlePreference ?? true, payload.subtitleRendererSupported, payload.media.subtitleOffsetMs ?? 0, signal, payload.media.selectedSubtitleRevision ?? undefined)
          signal.throwIfAborted()
          return execution.observe()
        }
        if (type === 'observe' || type === 'queue')
          return stoppedObservation ?? execution.observe()
        if (type === 'quiesce') return execution.quiesce(signal)
        if (type === 'stop') return stop(signal)
        if (type === 'prepare') {
          await prepare(payload, signal)
          return execution.observe()
        }
        if (type === 'advance') {
          const generation = payload.sourceGeneration
          const { snapshot: source, endpoint: owner } = session.current
          if (!generation || source?.viewing?.generation !== generation || source.transfer ||
            source.media?.kind !== 'video' || source.media.viewing?.titleKind !== 'episode' ||
            payload.media?.kind !== 'video' || !owner || source.activeIncarnationId !== owner.incarnationId ||
            mountedVideo.current !== source.media.publicId) {
            throw new Error('The episode playback has changed.')
          }
          if (!payload.sameFile) {
            const departing = execution.observe()
            try {
              await prepare(payload, signal)
              return await execution.execute('play', undefined, signal)
            } catch (error) {
              const { snapshot: current, endpoint: local } = session.current
              if (!signal.aborted && current?.viewing?.generation === generation && !current.transfer &&
                current.activeIncarnationId === owner.incarnationId && local?.incarnationId === owner.incarnationId &&
                mountedVideo.current !== source.media.publicId) {
                try {
                  await prepare({ ...payload, media: source.media, position: departing.position, desiredState: source.desiredState }, signal)
                  await execution.execute(source.desiredState === 'playing' ? 'play' : 'pause', undefined, signal)
                } catch (restoreFailure) {
                  useVideoPresentation.getState().reportError(restoreFailure)
                }
              }
              throw error
            }
          }
          if (payload.media.publicId !== mountedVideo.current) {
            throw new Error('The successor file no longer matches the presentation.')
          }
          await flushViewing(signal)
          signal.throwIfAborted()
          const transition = { generation, revision: command.revision }
          internalAdvance.current = transition
          try {
            const observation = execution.observe()
            if (observation.position < payload.position) {
              await execution.execute('seek', payload.position, signal)
            }
            const ready = execution.observe()
            return ready.observedState === 'playing'
              ? ready
              : await execution.execute('play', undefined, signal)
          } catch (error) {
            if (internalAdvance.current === transition) internalAdvance.current = null
            throw error
          }
        }
        if (type === 'load' || type === 'start') {
          await prepare(payload, signal)
          if (payload.desiredState === 'stopped') return stop(signal)
          return execution.execute(
            payload.desiredState === 'playing' ? 'play' : 'pause',
            undefined,
            signal
          )
        }
        if (type === 'volume' && stoppedObservation)
          return setStoppedVolume(stoppedObservation, payload.volume)
        if (stoppedObservation) await prepare(payload, signal)
        if (type === 'seek')
          return execution.execute('seek', payload.position, signal)
        if (type === 'volume')
          return execution.execute(
            'volume',
            payload.volume ?? undefined,
            signal
          )
        return execution.execute(type, undefined, signal)
      }
    }
    return registerPlaybackAdapter(adapter)
  }, [execution, flushViewing, selectSubtitle])

  return (
    <>
      <div hidden ref={parkingRef} />
      <ParkedEpisodeAutoplayNotice generation={ownsEpisode ? generation : undefined} />
    </>
  )
}

function ParkedEpisodeAutoplayNotice({ generation }: { generation: string | undefined }) {
  const countdown = useVideoPresentation((state) => state.cinemaAttached ? null : state.episodeCountdown)
  return countdown && generation === countdown.generation
    ? <EpisodeAutoplayNotice countdown={countdown} floating />
    : null
}
