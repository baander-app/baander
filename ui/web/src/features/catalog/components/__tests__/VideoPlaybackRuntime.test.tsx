import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { act, cleanup, render } from '@testing-library/react'
import type { EpisodeSuccessorResource, PlaybackCommandResource } from '@/shared/api-client/gen/endpoints'
import type {
  PlaybackExecutionAdapter,
  PlaybackObservation
} from '@/features/session/services/playback-execution'
import { setPartyPlaybackHold } from '@/features/party/services/party-playback-hold'
import { PARTY_ID } from '@/features/party/__tests__/party-fixtures'
import { usePartyStore } from '@/features/party/stores/party-store'
import { useVideoPresentation } from '../../stores/video-presentation-store'
import { joinWait, type PlaybackWaitingPort } from '../../hooks/playback-waiting'
import { VideoPlaybackRuntime } from '../VideoPlaybackRuntime'

const {
  execution,
  reports,
  adapters,
  playerOptions,
  session,
  request,
  presentationCommands,
  introState,
  playerState,
  autoplayState
} = vi.hoisted(() => ({
  introState: {
    segments: undefined as Array<{ episodePublicId: string; type: 'intro'; start: number; end: number }> | undefined,
    enabled: false
  },
  autoplayState: {
    enabled: false,
    successor: undefined as EpisodeSuccessorResource | undefined
  },
  playerState: {
    duration: 0,
    currentTime: 0,
    pendingSeekPosition: null,
    state: null as string | null,
    error: null as string | null
  },
  reports: { tick: vi.fn(), action: vi.fn(), flush: vi.fn(async () => {}) },
  adapters: [] as PlaybackExecutionAdapter[],
  playerOptions: [] as Array<{
    onCompleted?: () => void
    onViewingTick?: (position: number, playing: boolean, videoId: string) => void
    waiting?: PlaybackWaitingPort
  }>,
  request: vi.fn(),
  presentationCommands: {
    setQuality: vi.fn(),
    setSubtitle: vi.fn(),
    setSubtitleOffset: vi.fn(),
    setAudio: vi.fn(async () => {})
  },
  session: {
    snapshot: {
      activeIncarnationId: 'local',
      activeDestinationId: 'destination',
      transfer: null,
      media: { kind: 'video', publicId: 'video-1' },
      desiredState: 'playing'
    } as Record<string, unknown> | undefined,
    endpoint: { incarnationId: 'local' } as { incarnationId: string } | null,
    connected: true
  },
  execution: {
    localRecovery: {
      eligible: false,
      fence: () => null,
      rearmAfterRegistration: () => {}
    },
    ready: vi.fn(),
    prepare: vi.fn(),
    execute: vi.fn(),
    quiesce: vi.fn(),
    release: vi.fn(),
    observe: vi.fn()
  }
}))
vi.mock('../../hooks/use-video-intro-segments', async importOriginal => ({
  ...await importOriginal<typeof import('../../hooks/use-video-intro-segments')>(),
  useVideoIntroSegments: () => ({ data: introState.segments })
}))
vi.mock('@/features/settings/hooks/use-user-settings', () => ({
  useUserSetting: (key: string) => ({ data: { value: key === 'video.auto_skip_intro' ? introState.enabled : autoplayState.enabled } })
}))
vi.mock('../../hooks/use-episode-successor', async importOriginal => ({
  ...await importOriginal<typeof import('../../hooks/use-episode-successor')>(),
  useEpisodeSuccessor: () => ({ data: autoplayState.successor })
}))
vi.mock('../../hooks/use-video-viewing-reporter', () => ({
  useVideoViewingReporter: () => reports
}))
vi.mock('../../hooks/useBaanderPlayer', () => ({
  useBaanderPlayer: (options: { onCompleted?: () => void }) => {
    playerOptions.push(options)
    return {
      execution,
      presentationCommands,
      selectSubtitle: presentationCommands.setSubtitle,
      ...playerState
    }
  }
}))
vi.mock('@/features/session/hooks/use-playback-session', () => ({
  usePlaybackSession: () => session
}))
vi.mock('@/features/session/services/playback-execution', async importOriginal => ({
  ...await importOriginal<typeof import('@/features/session/services/playback-execution')>(),
  requestPlayback: request,
  registerPlaybackAdapter: (adapter: PlaybackExecutionAdapter) => {
    adapters.push(adapter)
    return () => {
      adapters.splice(adapters.indexOf(adapter), 1)
    }
  }
}))

const paused: PlaybackObservation = { observedState: 'paused', position: 0 }
const playing: PlaybackObservation = { observedState: 'playing', position: 0 }

function command(
  type: PlaybackCommandResource['type'],
  position: number,
  desiredState: 'playing' | 'paused'
): PlaybackCommandResource {
  return {
    id: 'command',
    attemptId: 'attempt',
    revision: 1,
    incarnationId: 'incarnation',
    epoch: 1,
    type,
    expiresAt: '2026-11-10T12:00:20Z',
    payload: {
      media: { kind: 'video', publicId: 'video-1' },
      queue: [],
      currentTrackIndex: 0,
      position,
      desiredState
    }
  } as PlaybackCommandResource
}

describe('VideoPlaybackRuntime', () => {
  beforeEach(() => {
    introState.segments = undefined
    introState.enabled = false
    autoplayState.enabled = false
    autoplayState.successor = undefined
    window.sessionStorage.clear()
    Object.assign(playerState, { duration: 0, currentTime: 0, state: null, error: null })
    useVideoPresentation.getState().select('')
    playerOptions.length = 0
    reports.flush.mockReset().mockResolvedValue(undefined)
    request.mockReset().mockResolvedValue(undefined)
    session.snapshot = {
      activeIncarnationId: 'local',
      activeDestinationId: 'destination',
      transfer: null,
      media: { kind: 'video', publicId: 'video-1' },
      desiredState: 'playing'
    }
    session.endpoint = { incarnationId: 'local' }
    execution.ready
      .mockReset()
      .mockRejectedValue(
        new Error('A prepare must not wait for the previous restore.')
      )
    execution.prepare.mockReset().mockResolvedValue(undefined)
    execution.quiesce.mockReset().mockResolvedValue(paused)
    execution.release.mockReset().mockResolvedValue({ observedState: 'stopped', position: 0 })
    execution.observe.mockReset().mockReturnValue(paused)
    execution.execute
      .mockReset()
      .mockImplementation(async (action: string) =>
        action === 'play' ? playing : paused
      )
    render(<VideoPlaybackRuntime />)
  })

  afterEach(() => {
    cleanup()
    setPartyPlaybackHold(null)
    usePartyStore.getState().reset()
    vi.useRealTimers()
  })

  const run = async (
    type: PlaybackCommandResource['type'],
    position: number,
    desiredState: 'playing' | 'paused'
  ) => {
    let observation: PlaybackObservation | undefined
    await act(async () => {
      observation = await adapters[0].execute(
        command(type, position, desiredState),
        AbortSignal.timeout(2000)
      )
    })
    return observation
  }

  const firstEpisode = { titleKind: 'episode' as const, titleId: 'episode-1' }
  const secondEpisode = { titleKind: 'episode' as const, titleId: 'episode-2' }

  const playEpisodeAt = async (position: number) => {
    const playingEpisode = command('start', position, 'playing')
    playingEpisode.payload.media = { kind: 'video', publicId: 'video-1', viewing: firstEpisode }
    session.snapshot = {
      ...session.snapshot,
      media: playingEpisode.payload.media,
      viewing: { generation: 'watching-episode-1', previousGeneration: null, cancelled: false },
      revision: 1
    }
    Object.assign(playerState, { duration: 90, currentTime: position, state: 'playing' })
    await act(async () => {
      await adapters[0].execute(playingEpisode, AbortSignal.timeout(2000))
      playerOptions.at(-1)?.onViewingTick?.(position, true, 'video-1')
    })
  }

  const candidate: EpisodeSuccessorResource = {
    sourceEpisodeId: firstEpisode.titleId,
    sourceVideoId: 'video-1',
    sourceDurationSeconds: 90,
    fileHash: 'hash',
    fileEndSourceEpisodeId: secondEpisode.titleId,
    fileEndSuccessor: null,
    creditsStartSeconds: 20,
    successorStartSeconds: 45,
    successor: {
      ...secondEpisode,
      videoId: 'video-1',
      title: 'Episode 2',
      seriesTitle: 'Series',
      seasonNumber: 1,
      episodeNumber: 2,
      posterUrl: null,
      positionSeconds: 0,
      lastPlayedAt: null,
      expiresAt: null
    }
  }

  it('shows a cancellable offer and keeps the playing episode when it is cancelled', async () => {
    autoplayState.enabled = true
    autoplayState.successor = candidate
    await playEpisodeAt(20)
    const offer = useVideoPresentation.getState().episodeCountdown
    expect(offer).toMatchObject({ title: 'Episode 2', seconds: 10 })
    act(() => offer?.cancel())
    expect(useVideoPresentation.getState().episodeCountdown).toBeNull()
    expect(request).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
      action: 'cancel-episode-advance', sourceGeneration: 'watching-episode-1'
    }))
    expect(useVideoPresentation.getState().viewing).toEqual(firstEpisode)
  })

  it('retries the same cancellation after the browser loses destination ownership', async () => {
    await playEpisodeAt(19)
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'performance'] })
    autoplayState.enabled = true
    autoplayState.successor = candidate
    playerState.currentTime = 20
    await act(async () => {
      useVideoPresentation.getState().select('video-1', { ...firstEpisode })
    })
    request.mockRejectedValueOnce(new Error('Connection interrupted.'))
    await act(async () => { useVideoPresentation.getState().episodeCountdown?.cancel() })
    expect(useVideoPresentation.getState().episodeCountdown).toBeNull()
    expect(request).toHaveBeenCalledTimes(1)

    await act(async () => {
      session.snapshot = { ...session.snapshot, activeIncarnationId: 'remote' }
      useVideoPresentation.getState().select('video-1', { ...firstEpisode })
      await vi.advanceTimersByTimeAsync(1_500)
    })
    expect(request).toHaveBeenCalledTimes(2)
    expect(request.mock.calls[1]).toEqual(request.mock.calls[0])
    expect(request.mock.calls[1][0]).toMatchObject({ action: 'cancel-episode-advance', sourceGeneration: 'watching-episode-1' })
  })

  it('runs an elapsed offer once with the source and destination identities', async () => {
    await playEpisodeAt(19)
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'performance'] })
    autoplayState.enabled = true
    autoplayState.successor = candidate
    playerState.currentTime = 20
    await act(async () => {
      useVideoPresentation.getState().select('video-1', { ...firstEpisode })
    })
    expect(useVideoPresentation.getState().episodeCountdown?.seconds).toBe(10)
    await act(async () => { await vi.advanceTimersByTimeAsync(12_000) })
    expect(useVideoPresentation.getState().episodeCountdown).toBeNull()
    expect(request).toHaveBeenCalledExactlyOnceWith(expect.objectContaining({
      action: 'advance-episode',
      sourceGeneration: 'watching-episode-1',
      incarnationId: 'local',
      targetEpisodeId: secondEpisode.titleId,
      targetVideoId: 'video-1',
      naturalEnd: false
    }))
  })

  it('waits for physical end with no credits marker, then pauses the old viewing before offering the next file', async () => {
    await playEpisodeAt(70)
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'performance'] })
    autoplayState.enabled = true
    autoplayState.successor = {
      ...candidate,
      creditsStartSeconds: null,
      fileEndSuccessor: { ...candidate.successor!, titleId: 'episode-after-file', videoId: 'another-file', title: 'Episode 3' }
    }
    await act(async () => {
      useVideoPresentation.getState().select('video-1', { ...firstEpisode })
    })
    expect(useVideoPresentation.getState().episodeCountdown).toBeNull()

    await act(async () => {
      playerState.state = 'ended'
      playerOptions.at(-1)?.onCompleted?.()
    })
    expect(useVideoPresentation.getState().episodeCountdown).toMatchObject({ title: 'Episode 3', seconds: 10 })
    await act(async () => { await vi.advanceTimersByTimeAsync(10_000) })
    expect(request.mock.calls.map(call => call[0])).toEqual([
      expect.objectContaining({ action: 'pause-video-at-end', generation: 'watching-episode-1' }),
      expect.objectContaining({ action: 'advance-episode', targetEpisodeId: 'episode-after-file', naturalEnd: true })
    ])
  })

  it('offers no next episode while this tab plays the party, and offers it again once the party lets the tab go', async () => {
    autoplayState.enabled = true
    autoplayState.successor = candidate
    usePartyStore.getState().follow(PARTY_ID)
    await playEpisodeAt(20)
    expect(useVideoPresentation.getState().episodeCountdown).toMatchObject({ title: 'Episode 2' })

    act(() => setPartyPlaybackHold({ partyId: PARTY_ID, takes: 'video' }))
    expect(useVideoPresentation.getState().episodeCountdown).toBeNull()

    // The account still takes part in the party, which now plays on another device.
    act(() => setPartyPlaybackHold(null))
    expect(useVideoPresentation.getState().episodeCountdown).toMatchObject({ title: 'Episode 2', seconds: 10 })
    expect(request).not.toHaveBeenCalled()
  })

  it('withdraws the offer when playback starts transferring and cannot advance the remote viewing', async () => {
    await playEpisodeAt(19)
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout', 'performance'] })
    autoplayState.enabled = true
    autoplayState.successor = candidate
    playerState.currentTime = 20
    const beforeTransfer = session.snapshot
    const rerender = () => useVideoPresentation.getState().select('video-1', { ...firstEpisode })
    await act(async () => { rerender() })
    expect(useVideoPresentation.getState().episodeCountdown?.seconds).toBe(10)

    await act(async () => {
      await vi.advanceTimersByTimeAsync(8_000)
      session.snapshot = { ...beforeTransfer, transfer: { state: 'preparing' } }
      rerender()
    })
    expect(useVideoPresentation.getState().episodeCountdown).toBeNull()

    await act(async () => {
      session.snapshot = { ...beforeTransfer, activeIncarnationId: 'remote' }
      rerender()
      await vi.advanceTimersByTimeAsync(12_000)
    })
    expect(request).not.toHaveBeenCalled()
  })

  it('keeps the file presentation and preserves a later cursor through a same-file advance', async () => {
    await playEpisodeAt(49)
    reports.flush.mockClear()
    execution.execute.mockClear()
    execution.prepare.mockClear()
    execution.observe.mockReturnValue({ observedState: 'playing', position: 49 })
    const advance = command('advance', 45, 'playing')
    advance.payload = {
      ...advance.payload,
      media: { kind: 'video', publicId: 'video-1', viewing: secondEpisode },
      sameFile: true,
      sourceGeneration: 'watching-episode-1'
    }

    await act(async () => {
      expect(await adapters[0].execute(advance, AbortSignal.timeout(2000)))
        .toEqual({ observedState: 'playing', position: 49 })
    })
    expect(reports.flush).toHaveBeenCalledTimes(1)
    expect(execution.execute).not.toHaveBeenCalled()
    expect(execution.prepare).not.toHaveBeenCalled()
    expect(useVideoPresentation.getState().viewing).toEqual(firstEpisode)

    const snapshot = {
      ...session.snapshot,
      media: advance.payload.media,
      viewing: { generation: 'watching-episode-2', previousGeneration: 'watching-episode-1', cancelled: false },
      revision: 2
    }
    await act(async () => {
      session.snapshot = snapshot
      playerOptions.at(-1)?.onViewingTick?.(49, false, 'video-1')
    })
    expect(useVideoPresentation.getState().viewing).toEqual(secondEpisode)
  })

  it('restores the departing file when loading a different successor fails', async () => {
    await playEpisodeAt(70)
    execution.observe.mockReturnValue({ observedState: 'playing', position: 70 })
    execution.prepare.mockRejectedValueOnce(new Error('The successor cannot play.'))
    const advance = command('advance', 0, 'playing')
    advance.payload = {
      ...advance.payload,
      media: { kind: 'video', publicId: 'video-2', viewing: secondEpisode },
      sameFile: false,
      sourceGeneration: 'watching-episode-1'
    }

    await act(async () => {
      await expect(adapters[0].execute(advance, AbortSignal.timeout(2000))).rejects.toThrow('The successor cannot play.')
    })

    expect(useVideoPresentation.getState().videoId).toBe('video-1')
    expect(useVideoPresentation.getState().viewing).toEqual(firstEpisode)
    expect(execution.prepare).toHaveBeenLastCalledWith(70, true, expect.any(AbortSignal))
    expect(execution.execute).toHaveBeenLastCalledWith('play', undefined, expect.any(AbortSignal))
  })

  it('waits for a ready playing observation before automatic skipping', async () => {
    introState.enabled = true
    introState.segments = [{ episodePublicId: 'episode', type: 'intro', start: 10, end: 40 }]
    Object.assign(playerState, { duration: 100, currentTime: 20, state: 'playing' })
    await run('start', 20, 'playing')
    expect(request).not.toHaveBeenCalled()
    await act(async () => {
      playerOptions.at(-1)?.onViewingTick?.(20, true, 'video-1')
    })
    expect(request).toHaveBeenCalledWith({ action: 'seek-intro', position: 40, expected: { videoId: 'video-1', viewing: null, destinationId: 'destination', incarnationId: 'local' } })
    expect(reports.tick).toHaveBeenCalledWith(20, true, 'video-1')
  })

  it('uses a qualified playing observation when an attachment still has loaded display state', async () => {
    introState.enabled = true
    introState.segments = [{ episodePublicId: 'episode', type: 'intro', start: 14, end: 18 }]
    Object.assign(playerState, { duration: 30, currentTime: 14, state: 'loaded' })
    await run('start', 14, 'playing')
    await act(async () => {
      playerOptions.at(-1)?.onViewingTick?.(14, true, 'video-1')
    })
    expect(request).toHaveBeenCalledWith({
      action: 'seek-intro',
      position: 18,
      expected: { videoId: 'video-1', viewing: null, destinationId: 'destination', incarnationId: 'local' }
    })
  })

  it('does not automatically seek when another destination owns playback', async () => {
    introState.enabled = true
    introState.segments = [{ episodePublicId: 'episode', type: 'intro', start: 10, end: 40 }]
    Object.assign(playerState, { duration: 100, currentTime: 20, state: 'playing' })
    await run('start', 20, 'playing')
    session.snapshot!.activeIncarnationId = 'remote'
    await act(async () => {
      playerOptions.at(-1)?.onViewingTick?.(20, true, 'video-1')
    })
    expect(request).not.toHaveBeenCalled()
  })

  it('restores the opened title from the handoff command with its exact file cursor', async () => {
    const supplied = command('start', 83, 'playing')
    const viewing = { titleKind: 'extra' as const, titleId: 'selectedTitle00000001' }
    supplied.payload.media = { kind: 'video', publicId: 'video-1', viewing }
    await act(async () => {
      await adapters[0].execute(supplied, AbortSignal.timeout(2000))
    })
    expect(useVideoPresentation.getState().viewing).toEqual(viewing)
    expect(execution.prepare).toHaveBeenCalledWith(83, true, expect.any(AbortSignal))
  })

  it('flushes the final file observation before clearing the stopped viewing context', async () => {
    await run('start', 0, 'playing')
    let finish!: () => void
    reports.flush.mockImplementationOnce(() => new Promise(resolve => { finish = resolve }))
    let stopping!: Promise<PlaybackObservation>
    await act(async () => {
      stopping = adapters[0].execute(command('stop', 0, 'paused'), AbortSignal.timeout(2000))
      await Promise.resolve()
    })
    expect(useVideoPresentation.getState().videoId).toBe('video-1')
    await act(async () => {
      finish()
      await stopping
    })
    expect(useVideoPresentation.getState().videoId).toBe('')
    expect(useVideoPresentation.getState().viewing).toBeNull()
  })

  it('leaves reaching the cursor to the player, which may supersede a pending restore', async () => {
    const observation = await run('prepare', 223.59, 'playing')

    expect(useVideoPresentation.getState().videoId).toBe('video-1')
    expect(execution.prepare).toHaveBeenCalledTimes(1)
    expect(execution.prepare.mock.calls[0].slice(0, 2)).toEqual([223.59, true])
    // Neither a wait for the previous restore nor a seek of its own.
    expect(execution.ready).not.toHaveBeenCalled()
    expect(execution.execute).not.toHaveBeenCalled()
    expect(observation).toEqual(paused)
  })

  it('prepares a paused cursor as paused, so it stays where it is', async () => {
    await run('start', 223.59, 'paused')

    expect(execution.prepare.mock.calls[0].slice(0, 2)).toEqual([223.59, false])
    expect(execution.execute.mock.calls.map((call) => call[0])).toEqual([
      'pause'
    ])
  })

  it('starts playback after preparing the cursor', async () => {
    const observation = await run('start', 0, 'playing')

    expect(execution.prepare.mock.calls[0].slice(0, 2)).toEqual([0, true])
    expect(execution.execute.mock.calls.map((call) => call[0])).toEqual([
      'play'
    ])
    expect(observation).toEqual(playing)
  })

  it('stops a failed next movie before retrying after the previous movie stopped', async () => {
    await run('prepare', 10, 'paused')
    execution.execute.mockResolvedValueOnce({ observedState: 'stopped', position: 10 })
    await run('stop', 10, 'paused')
    expect(useVideoPresentation.getState().videoId).toBe('')

    const nextCommand = command('start', 0, 'playing')
    nextCommand.payload.media = { kind: 'video', publicId: 'video-2' }
    execution.prepare.mockRejectedValueOnce(new Error('No video encoder slot is available.'))
    await act(async () => {
      await expect(adapters[0].execute(nextCommand, AbortSignal.timeout(2000)))
        .rejects.toThrow('No video encoder slot is available.')
    })
    expect(useVideoPresentation.getState().videoId).toBe('video-2')

    execution.execute.mockResolvedValueOnce({ observedState: 'stopped', position: 0 })
    await run('stop', 0, 'paused')
    expect(execution.execute.mock.calls.map(call => call[0])).toEqual(['stop', 'stop'])
    expect(useVideoPresentation.getState().videoId).toBe('')

    await act(async () => {
      expect(await adapters[0].execute(nextCommand, AbortSignal.timeout(2000))).toEqual(playing)
    })
    expect(useVideoPresentation.getState().videoId).toBe('video-2')
    expect(execution.execute.mock.calls.map(call => call[0])).toEqual(['stop', 'stop', 'play'])
  })

  it('releases a video it only prepared and closes the presentation without an owned stop', async () => {
    await run('prepare', 10, 'paused')
    expect(useVideoPresentation.getState().videoId).toBe('video-1')
    execution.execute.mockClear()
    execution.release.mockResolvedValueOnce({ observedState: 'stopped', position: 10 })

    let observation: PlaybackObservation | undefined
    await act(async () => {
      observation = await adapters[0].release!(AbortSignal.timeout(2000))
    })

    expect(observation).toEqual({ observedState: 'stopped', position: 10 })
    expect(execution.release).toHaveBeenCalledOnce()
    expect(execution.execute).not.toHaveBeenCalled()
    expect(useVideoPresentation.getState().videoId).toBe('')
  })

  it('mounts a new player when the video its player failed on is loaded again, keeping the wait', async () => {
    await run('prepare', 10, 'playing')
    Object.assign(playerState, { state: 'error', error: 'This video could not be played.' })
    // Selecting the video with its title renders the runtime again, which takes up the failed player.
    await act(async () => {
      useVideoPresentation.getState().select('video-1', { titleKind: 'movie', titleId: 'movie-1' })
    })
    act(() => useVideoPresentation.getState().beginWaiting('start', 750, 1000))
    const retried = useVideoPresentation.getState().waiting
    execution.quiesce.mockClear()
    execution.prepare.mockClear()
    const selected: string[] = []
    const unsubscribe = useVideoPresentation.subscribe((state, previous) => {
      if (state.videoId !== previous.videoId) selected.push(state.videoId)
    })

    await run('prepare', 750, 'playing')
    unsubscribe()

    expect(selected).toEqual(['', 'video-1'])
    expect(execution.quiesce).not.toHaveBeenCalled()
    expect(execution.prepare).toHaveBeenCalledWith(750, true, expect.any(AbortSignal))
    expect(useVideoPresentation.getState().waiting).toBe(retried)
  })

  it('quiesces the mounted video before it prepares the next command', async () => {
    await run('prepare', 10, 'paused')
    execution.prepare.mockClear()

    await run('prepare', 0, 'playing')

    expect(execution.quiesce).toHaveBeenCalledTimes(1)
    expect(execution.quiesce.mock.invocationCallOrder[0]).toBeLessThan(
      execution.prepare.mock.invocationCallOrder[0]
    )
  })

  // The player reports that its video played to the end.
  const complete = async () => {
    await run('start', 0, 'playing')
    await act(async () => {
      playerOptions.at(-1)!.onCompleted!()
    })
  }

  it('asks the session to pause once when its video ends as the active runner of a playing session', async () => {
    await complete()

    expect(request.mock.calls).toEqual([[{
      action: 'pause-video-at-end',
      incarnationId: 'local',
      videoId: 'video-1',
      viewing: null,
      generation: null
    }]])
  })

  // Mounts the runtime anew on the session as arranged, with the video selected, and ends the video.
  const completeOn = async (arrange: () => void) => {
    await run('start', 0, 'playing')
    arrange()
    cleanup()
    render(<VideoPlaybackRuntime />)
    useVideoPresentation.getState().select('video-1')
    await act(async () => {
      await Promise.resolve()
    })
    await act(async () => {
      playerOptions.at(-1)!.onCompleted!()
    })
  }

  it('asks once per reported end', async () => {
    await completeOn(() => {})
    expect(request).toHaveBeenCalledTimes(1)

    await act(async () => {
      playerOptions.at(-1)!.onCompleted!()
    })
    expect(request).toHaveBeenCalledTimes(2)
  })

  it.each([
    [
      'another endpoint is the active runner',
      () => {
        session.snapshot!.activeIncarnationId = 'remote'
      }
    ],
    [
      'no runner is active',
      () => {
        session.snapshot!.activeIncarnationId = null
      }
    ],
    [
      'this browser has no endpoint',
      () => {
        session.endpoint = null
      }
    ],
    [
      'the session is already paused',
      () => {
        session.snapshot!.desiredState = 'paused'
      }
    ],
    [
      'the session plays another video',
      () => {
        session.snapshot!.media = { kind: 'video', publicId: 'video-2' }
      }
    ],
    [
      'the session plays music',
      () => {
        session.snapshot!.media = { kind: 'song', publicId: 'video-1' }
      }
    ],
    [
      'a transfer is in flight',
      () => {
        session.snapshot!.transfer = { state: 'preparing' }
      }
    ],
    [
      'there is no session snapshot',
      () => {
        session.snapshot = undefined
      }
    ]
  ])('sends nothing at the end when %s', async (_reason, arrange) => {
    await completeOn(arrange)

    expect(request).not.toHaveBeenCalled()
  })

  it('shows a refused pause like any other playback request and leaves the completion alone', async () => {
    request.mockRejectedValue(
      new Error('A previous playback result is unconfirmed.')
    )

    await complete()
    await act(async () => {
      await Promise.resolve()
    })

    expect(useVideoPresentation.getState().error).toBe(
      'A previous playback result is unconfirmed.'
    )
    expect(execution.execute.mock.calls.map((call) => call[0])).toEqual([
      'play'
    ])
  })

  it('routes an explicit subtitle choice through the current session identity', async () => {
    await run('prepare', 0, 'paused')
    const commands = useVideoPresentation.getState().commands!
    commands.setSubtitle('s2')
    expect(request).toHaveBeenCalledWith({
      action: 'subtitle',
      media: { kind: 'video', publicId: 'video-1', selectedSubtitleKey: 's2', selectedSubtitleRevision: undefined, subtitleOffsetMs: 0 },
      persistSubtitlePreference: true,
      expected: { videoId: 'video-1', viewing: null, destinationId: 'destination', incarnationId: 'local' }
    })
    expect(presentationCommands.setSubtitle).not.toHaveBeenCalled()
  })

  it('applies target rendering capability before preparing a handed-off video', async () => {
    const next = command('prepare', 0, 'paused')
    next.payload.media = { kind: 'video', publicId: 'video-1', selectedSubtitleKey: 's2', selectedSubtitleRevision: 'accepted-revision' }
    next.payload.subtitleRendererSupported = false
    await act(async () => {
      render(<VideoPlaybackRuntime />)
    })
    const signal = AbortSignal.timeout(2000)
    await act(async () => {
      await adapters[0].execute(next, signal)
    })
    expect(presentationCommands.setSubtitle).toHaveBeenCalledWith('s2', false, false, 0, signal, 'accepted-revision')
    expect(presentationCommands.setSubtitle.mock.invocationCallOrder[0]).toBeLessThan(execution.prepare.mock.invocationCallOrder[0])
  })

  it('does not prepare a delayed receiver command when its selected subtitle revision was replaced', async () => {
    const next = command('prepare', 0, 'paused')
    next.payload.media = { kind: 'video', publicId: 'video-1', selectedSubtitleKey: 's2', selectedSubtitleRevision: 'old-revision' }
    next.payload.subtitleRendererSupported = false
    let rejectSelection!: (error: Error) => void
    presentationCommands.setSubtitle.mockImplementationOnce(() => new Promise<void>((_resolve, reject) => { rejectSelection = reject }))
    await act(async () => { render(<VideoPlaybackRuntime />) })
    const signal = new AbortController().signal
    const preparation = adapters[0].prepare(next.payload, signal)
    const rejected = expect(preparation).rejects.toThrow('subtitle_selection_stale')
    await vi.waitFor(() => expect(presentationCommands.setSubtitle).toHaveBeenCalledWith('s2', false, false, 0, signal, 'old-revision'))
    rejectSelection(new Error('subtitle_selection_stale'))
    await rejected
    expect(execution.prepare).not.toHaveBeenCalled()
  })

  it('uses the receiver command signal while its selected subtitle is still preparing', async () => {
    const next = command('prepare', 0, 'paused')
    next.payload.media = { kind: 'video', publicId: 'video-1', selectedSubtitleKey: 's2' }
    next.payload.subtitleRendererSupported = false
    const controller = new AbortController()
    presentationCommands.setSubtitle.mockImplementationOnce((...args: unknown[]) => new Promise<void>((_resolve, reject) => {
      const signal = args[4] as AbortSignal
      signal.addEventListener('abort', () => reject(signal.reason), { once: true })
    }))
    await act(async () => { render(<VideoPlaybackRuntime />) })
    const preparation = adapters[0].prepare(next.payload, controller.signal)
    const rejected = expect(preparation).rejects.toMatchObject({ name: 'AbortError' })
    await vi.waitFor(() => expect(presentationCommands.setSubtitle).toHaveBeenCalled())
    expect(execution.prepare).not.toHaveBeenCalled()
    controller.abort()
    await rejected
    expect(presentationCommands.setSubtitle).toHaveBeenCalledExactlyOnceWith('s2', false, false, 0, controller.signal, undefined)
    expect(execution.prepare).not.toHaveBeenCalled()
  })

  it('fences previously published presentation commands after local ownership changes', async () => {
    await run('prepare', 0, 'paused')
    const commands = useVideoPresentation.getState().commands!
    expect(commands).not.toBeNull()
    commands.setSubtitleOffset(100)
    expect(request).toHaveBeenCalledWith(expect.objectContaining({ action: 'subtitle', persistSubtitlePreference: false, media: expect.objectContaining({ subtitleOffsetMs: 100 }) }))
    session.snapshot!.activeIncarnationId = 'remote'
    expect(() => commands.setSubtitleOffset(200)).toThrow(
      'local video destination'
    )
    await expect(commands.setAudio(3, 100)).rejects.toThrow(
      'local video destination'
    )
  })

  it.each(['audio', 'quality'] as const)(
    'rejects an in-flight %s completion after ownership changes',
    async (selection) => {
      await run('prepare', 0, 'paused')
      const commands = useVideoPresentation.getState().commands!
      let complete!: () => void
      const operation = new Promise<void>((resolve) => {
        complete = resolve
      })
      if (selection === 'quality') {
        presentationCommands.setQuality.mockImplementationOnce(() => operation)
      } else {
        presentationCommands.setAudio.mockImplementationOnce(() => operation)
      }
      const change = selection === 'quality'
        ? commands.setQuality('480p')
        : commands.setAudio(3, 100)
      session.snapshot!.activeIncarnationId = 'remote'
      complete()
      await expect(change).rejects.toMatchObject({ name: 'AbortError' })
    }
  )

  it('fences commands belonging to a video that was replaced', async () => {
    await run('prepare', 0, 'paused')
    const commands = useVideoPresentation.getState().commands!
    act(() => useVideoPresentation.getState().select('video-2'))
    await expect(commands.setQuality('auto')).rejects.toThrow('local video destination')
  })

  it('keeps the player\'s wait in the presentation store and ends it in the update that shows its failure', async () => {
    const port = playerOptions.at(-1)!.waiting!
    act(() => port.update((current) => joinWait(current, 'skip', 40, 1000)))
    expect(useVideoPresentation.getState().waiting).toMatchObject({ cause: 'skip', target: 40, joined: true })
    expect(port.read()).toBe(useVideoPresentation.getState().waiting)

    const seen: Array<{ waiting: boolean; error: string | null }> = []
    const unsubscribe = useVideoPresentation.subscribe((state) => {
      seen.push({ waiting: state.waiting !== null, error: state.error })
    })
    Object.assign(playerState, { state: 'error', error: 'The video could not be played.' })
    // Selecting the video renders the runtime again, which publishes the failed player.
    await act(async () => {
      useVideoPresentation.getState().select('video-1')
    })
    unsubscribe()

    expect(useVideoPresentation.getState()).toMatchObject({ state: 'error', waiting: null })
    expect(seen).toContainEqual({ waiting: false, error: 'The video could not be played.' })
    expect(seen).not.toContainEqual({ waiting: true, error: 'The video could not be played.' })
  })
})
