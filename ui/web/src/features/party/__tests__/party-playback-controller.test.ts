import { afterEach, beforeEach, describe, expect, it, vi, type Mocked } from 'vitest'
import type {
  PartyMemberResource,
  PartySessionResource,
} from '@/shared/api-client/gen/endpoints'
import type { PlaybackIntent } from '@/features/session/services/playback-execution'
import type { PartyMediaObservation, PartyMusicOutput, PartyVideoOutput } from '../services/party-media-outputs'
import {
  PartyPlaybackController,
  type PartyPlaybackPorts,
  type PartyPlaybackTimers,
} from '../services/party-playback-controller'
import { partyPlaybackHold, setPartyPlaybackHold } from '../services/party-playback-hold'
import type { PartyPlaybackReport, PartySocket } from '../services/party-socket'
import { usePartyPlaybackStore } from '../stores/party-playback-store'
import { usePartyStore } from '../stores/party-store'
import { HOST_ID, PARTY_ID, partyState } from './party-fixtures'

const MEMBER_ID = 'memberBo0000000000001'
const DEVICE = 'tabKitchen00000000001'
const OTHER_DEVICE = 'tabPhone0000000000001'
const SONG_ITEM = 'itemHarbour0000000001'
const SONG_ID = 'songHarbour0000000001'
/** 20:00:00 on the server clock, ten seconds after the fixtures' anchor at 120 s. */
const SERVER_NOW = Date.parse('2026-12-12T20:00:00.000Z')

interface FakeMedia {
  state: PartyMediaObservation
}

type FakeMusic = FakeMedia & Mocked<PartyMusicOutput>

type FakeVideo = FakeMedia & Mocked<PartyVideoOutput>

function mediaState(): PartyMediaObservation {
  return {
    position: 0,
    paused: true,
    ended: false,
    buffering: false,
    settling: false,
  }
}

function fakeMusic(): FakeMusic {
  const state = mediaState()
  return {
    state,
    claim: vi.fn<() => void>(),
    release: vi.fn<() => void>(),
    element: vi.fn(() => document.createElement('audio')),
    load: vi.fn(async (_id: string, _url: string, position: number) => {
      state.position = position
      state.paused = true
    }),
    play: vi.fn(async () => {
      state.paused = false
    }),
    pause: vi.fn(() => {
      state.paused = true
    }),
    seek: vi.fn(async (position: number) => {
      state.position = position
    }),
    setRate: vi.fn<(rate: number) => void>(),
    observe: vi.fn(() => ({ ...state })),
    outputLatency: vi.fn(() => null),
  }
}

function fakeVideo(): FakeVideo {
  const state = mediaState()
  return {
    state,
    load: vi.fn(async (_id: string, _party: string, position: number) => {
      state.position = position
      state.paused = true
    }),
    play: vi.fn(async () => {
      state.paused = false
    }),
    pause: vi.fn(async () => {
      state.paused = true
    }),
    seek: vi.fn(async (position: number) => {
      state.position = position
    }),
    setRate: vi.fn<(rate: number) => void>(),
    setVolume: vi.fn<(volume: number) => void>(),
    observe: vi.fn(() => ({ ...state })),
    stop: vi.fn(async () => {
      state.paused = true
    }),
  }
}

function fakeSocket() {
  return {
    clock: {
      serverNow: vi.fn<() => number | null>(() => SERVER_NOW),
      restart: vi.fn(),
    },
    playHere: vi.fn(() => true),
    stepOut: vi.fn(() => 'request-step'),
    returnToParty: vi.fn(() => 'request-return'),
    command: vi.fn(() => 'request-command'),
    report: vi.fn<(report: PartyPlaybackReport) => boolean>(() => true),
    leave: vi.fn(() => {
      usePartyStore.getState().unfollow()
      return true
    }),
    unfollow: vi.fn(() => usePartyStore.getState().unfollow()),
  }
}

function member(overrides: Partial<PartyMemberResource> = {}): PartyMemberResource {
  return {
    publicId: 'partMemberBo000000001',
    userId: MEMBER_ID,
    displayName: 'Bo',
    role: 'member',
    state: 'following',
    syncHealth: 'in_sync',
    loaded: false,
    followDevice: DEVICE,
    ...overrides,
  }
}

/** A playing jam on a four-minute song, ten seconds into its anchor, that this tab follows. */
function jamState(overrides: Partial<PartySessionResource> = {}, own: Partial<PartyMemberResource> = {}): PartySessionResource {
  return partyState({
    kind: 'jam',
    videoId: null,
    currentItem: {
      publicId: SONG_ITEM,
      mediaKind: 'song',
      mediaId: SONG_ID,
      state: 'queued',
      duration: 240,
    },
    queue: [
      {
        publicId: SONG_ITEM,
        mediaKind: 'song',
        mediaId: SONG_ID,
        state: 'queued',
        title: 'Harbour Lights',
        subtitle: 'Havnedrengene',
        addedBy: HOST_ID,
        addedByName: 'Anna',
      },
    ],
    members: [member(own)],
    ...overrides,
  })
}

interface Harness {
  controller: PartyPlaybackController
  ports: PartyPlaybackPorts & {
    pausePersonal: ReturnType<typeof vi.fn>
    forward: ReturnType<typeof vi.fn>
    addToParty: ReturnType<typeof vi.fn>
    resumeAudio: ReturnType<typeof vi.fn>
    applyVolume: ReturnType<typeof vi.fn>
    notify: ReturnType<typeof vi.fn>
  }
  socket: ReturnType<typeof fakeSocket>
  music: FakeMusic
  video: FakeVideo
  /** Runs one step of the sync loop, as its interval does. */
  tick: () => void
  /** Moves the local and the server clock on. */
  advance: (ms: number) => void
}

let running: Harness | null = null

function startController(): Harness {
  const socket = fakeSocket()
  const music = fakeMusic()
  const video = fakeVideo()
  let interval: (() => void) | null = null
  let now = 1_000_000
  let serverNow = SERVER_NOW
  socket.clock.serverNow.mockImplementation(() => serverNow)
  const timers: PartyPlaybackTimers = {
    setInterval: callback => {
      interval = callback
      return 1
    },
    clearInterval: () => {
      interval = null
    },
    now: () => now,
  }
  const ports = {
    socket: () => socket as unknown as PartySocket,
    deviceId: async () => DEVICE,
    userId: () => MEMBER_ID,
    music: () => music,
    video: () => video,
    songSource: async (_element: HTMLAudioElement, songId: string, partyId: string) =>
      `/api/stream/track?id=${songId}&party=${partyId}`,
    pausePersonal: vi.fn(async () => {}),
    stopRadio: vi.fn(),
    resumeAudio: vi.fn(),
    applyVolume: vi.fn(),
    forward: vi.fn(async () => {}),
    addToParty: vi.fn(async () => {}),
    leaveOverHttp: vi.fn(async () => {}),
    notify: vi.fn(),
  }
  const controller = new PartyPlaybackController(ports, timers)
  controller.start()
  running = {
    controller,
    ports,
    socket,
    music,
    video,
    tick: () => interval?.(),
    advance: ms => {
      now += ms
      serverNow += ms
    },
  }
  return running
}

function follow(party: PartySessionResource) {
  usePartyStore.getState().follow(party.publicId)
  usePartyStore.getState().applyState(party)
}

/** Lets the controller's pending promises settle. */
async function settle() {
  for (let round = 0; round < 20; round++) {
    await Promise.resolve()
  }
}

/** Starts the controller on a jam this tab follows and waits until its song plays in sync. */
async function playingJam(overrides: Partial<PartySessionResource> = {}) {
  follow(jamState(overrides))
  const harness = startController()
  await vi.waitFor(() => expect(harness.music.play).toHaveBeenCalled())
  await settle()
  return harness
}

beforeEach(() => {
  usePartyStore.getState().reset()
  usePartyPlaybackStore.getState().reset()
})

afterEach(() => {
  running?.controller.dispose()
  running = null
  setPartyPlaybackHold(null)
  usePartyStore.getState().reset()
})

describe('party playback controller', () => {
  it('pauses personal playback, takes the music players and joins the jam at its position', async () => {
    const { music, ports, socket } = await playingJam()

    expect(ports.pausePersonal).toHaveBeenCalledOnce()
    expect(ports.pausePersonal.mock.invocationCallOrder[0]).toBeLessThan(music.claim.mock.invocationCallOrder[0])
    expect(partyPlaybackHold()).toEqual({
      partyId: PARTY_ID,
      takes: 'song',
    })
    expect(music.load).toHaveBeenCalledWith(
      SONG_ID,
      `/api/stream/track?id=${SONG_ID}&party=${PARTY_ID}`,
      130,
      expect.any(AbortSignal),
    )
    // The join seeks once to the party's position, ahead by the time a seek is taken to need.
    expect(music.seek).toHaveBeenCalledOnce()
    expect(music.seek.mock.calls[0][0]).toBeCloseTo(130.25, 5)
    expect(usePartyPlaybackStore.getState().mode).toBe('following')
    expect(socket.report).toHaveBeenCalledWith(expect.objectContaining({
      deviceId: DEVICE,
      itemId: SONG_ITEM,
      loaded: true,
    }))
  })

  it('nudges the rate for a small drift and leaves the position alone', async () => {
    const harness = await playingJam()
    harness.music.seek.mockClear()
    harness.music.setRate.mockClear()
    harness.advance(1_000)
    // One second on, the party stands at 131; the song stands 0.3 s behind it.
    harness.music.state.position = 130.7

    harness.tick()

    expect(harness.music.seek).not.toHaveBeenCalled()
    expect(harness.music.setRate).toHaveBeenCalledOnce()
    expect(harness.music.setRate.mock.calls[0][0]).toBeGreaterThan(1)
  })

  it('reports every two seconds from the following device', async () => {
    const harness = await playingJam()
    harness.socket.report.mockClear()

    harness.advance(1_000)
    harness.music.state.position = 131
    harness.tick()
    expect(harness.socket.report).not.toHaveBeenCalled()

    harness.advance(1_000)
    harness.music.state.position = 132
    harness.tick()
    expect(harness.socket.report).toHaveBeenCalledOnce()
    expect(harness.socket.report).toHaveBeenCalledWith(expect.objectContaining({
      deviceId: DEVICE,
      itemId: SONG_ITEM,
      health: 'in_sync',
      position: 132,
      drift: 0,
      loaded: true,
      ended: false,
    }))
  })

  it('plays nothing and reports nothing while the member follows on no device', async () => {
    follow(jamState({}, { followDevice: null }))
    const harness = startController()
    await vi.waitFor(() => expect(usePartyPlaybackStore.getState().mode).toBe('standby'))

    harness.advance(5_000)
    harness.tick()
    await settle()

    expect(harness.ports.pausePersonal).not.toHaveBeenCalled()
    expect(harness.music.load).not.toHaveBeenCalled()
    expect(harness.socket.report).not.toHaveBeenCalled()
    expect(partyPlaybackHold()).toBeNull()
  })

  it('keeps the question about a held start open through party updates and drops it on leaving', async () => {
    follow(jamState({}, { followDevice: null }))
    const harness = startController()
    await vi.waitFor(() => expect(usePartyPlaybackStore.getState().mode).toBe('standby'))
    const song: PlaybackIntent = {
      action: 'load',
      media: {
        kind: 'song',
        publicId: 'songTideOne0000000001',
      },
      queue: ['songTideOne0000000001'],
      currentTrackIndex: 0,
      position: 0,
      desiredState: 'playing',
    }

    expect(harness.controller.route(song)).toBe(true)
    usePartyStore.getState().applyState(jamState({ revision: 2 }, { followDevice: null }))

    expect(usePartyPlaybackStore.getState().mode).toBe('standby')
    expect(usePartyPlaybackStore.getState().pendingStart).toEqual({
      intent: song,
      addable: true,
    })

    usePartyStore.getState().unfollow()

    expect(usePartyPlaybackStore.getState().mode).toBe('idle')
    expect(usePartyPlaybackStore.getState().pendingStart).toBeNull()
  })

  it('stops here when another device takes the following role, and plays here again from this tab', async () => {
    const harness = await playingJam()

    usePartyStore.getState().applyState(jamState({ revision: 2 }, { followDevice: OTHER_DEVICE }))

    expect(usePartyPlaybackStore.getState().mode).toBe('elsewhere')
    expect(harness.music.release).toHaveBeenCalledOnce()
    expect(partyPlaybackHold()).toBeNull()
    harness.socket.report.mockClear()
    harness.advance(3_000)
    harness.tick()
    expect(harness.socket.report).not.toHaveBeenCalled()

    expect(harness.controller.playHere()).toBe(true)
    expect(harness.ports.resumeAudio).toHaveBeenCalledOnce()
    expect(harness.socket.playHere).toHaveBeenCalledWith(DEVICE)

    harness.music.play.mockClear()
    usePartyStore.getState().applyState(jamState({ revision: 3 }, { followDevice: DEVICE }))
    await vi.waitFor(() => expect(harness.music.play).toHaveBeenCalled())
    expect(usePartyPlaybackStore.getState().mode).toBe('following')
    expect(harness.music.claim).toHaveBeenCalledTimes(2)
  })

  it('steps out locally and tells the party when a member without control pauses', async () => {
    const harness = await playingJam()

    expect(harness.controller.route({ action: 'pause' })).toBe(true)

    expect(harness.socket.stepOut).toHaveBeenCalledOnce()
    expect(harness.socket.command).not.toHaveBeenCalled()
    expect(harness.music.state.paused).toBe(true)
    expect(usePartyPlaybackStore.getState().mode).toBe('stepped-out')

    // Stepped out, the loop leaves the song where the member paused it.
    harness.music.seek.mockClear()
    harness.music.play.mockClear()
    harness.advance(3_000)
    harness.tick()
    await settle()
    expect(harness.music.seek).not.toHaveBeenCalled()
    expect(harness.music.play).not.toHaveBeenCalled()

    usePartyStore.getState().applyState(jamState({ revision: 2 }, { state: 'stepped_out' }))
    expect(usePartyPlaybackStore.getState().mode).toBe('stepped-out')

    harness.controller.backToParty()
    expect(harness.socket.returnToParty).toHaveBeenCalledOnce()
    await vi.waitFor(() => expect(harness.music.play).toHaveBeenCalled())
    // Back to the party seeks to the party's position: 133 s, three seconds on.
    expect(harness.music.seek).toHaveBeenCalledOnce()
    expect(harness.music.seek.mock.calls[0][0]).toBeGreaterThanOrEqual(133)
    expect(usePartyPlaybackStore.getState().mode).toBe('following')
  })

  it('pauses the whole party when control is shared', async () => {
    const harness = await playingJam({ controlShared: true })

    expect(harness.controller.route({ action: 'pause' })).toBe(true)

    expect(harness.socket.command).toHaveBeenCalledWith({ action: 'pause' })
    expect(harness.socket.stepOut).not.toHaveBeenCalled()
    expect(usePartyPlaybackStore.getState().mode).toBe('following')
  })

  it('asks before an album starts during a jam and adds it to the party instead', async () => {
    const harness = await playingJam()
    const album: PlaybackIntent = {
      action: 'load',
      media: {
        kind: 'song',
        publicId: 'songTideOne0000000001',
      },
      queue: ['songTideOne0000000001', 'songTideTwo0000000002'],
      currentTrackIndex: 0,
      position: 0,
      desiredState: 'playing',
    }

    expect(harness.controller.route(album)).toBe(true)
    expect(usePartyPlaybackStore.getState().pendingStart).toEqual({
      intent: album,
      addable: true,
    })

    await harness.controller.resolvePendingStart('add')

    expect(harness.ports.addToParty.mock.calls).toEqual([
      [PARTY_ID, { type: 'song', id: 'songTideOne0000000001' }],
      [PARTY_ID, { type: 'song', id: 'songTideTwo0000000002' }],
    ])
    expect(harness.ports.forward).not.toHaveBeenCalled()
    expect(usePartyStore.getState().sessionId).toBe(PARTY_ID)
    expect(usePartyPlaybackStore.getState().pendingStart).toBeNull()
  })

  it('leaves the party and then plays the album when the member chooses to', async () => {
    const harness = await playingJam()
    const album: PlaybackIntent = {
      action: 'load',
      media: {
        kind: 'song',
        publicId: 'songTideOne0000000001',
      },
      queue: ['songTideOne0000000001'],
      currentTrackIndex: 0,
      position: 0,
      desiredState: 'playing',
    }
    harness.controller.route(album)

    await harness.controller.resolvePendingStart('leave')

    expect(harness.socket.leave).toHaveBeenCalledOnce()
    expect(harness.music.release).toHaveBeenCalledOnce()
    expect(partyPlaybackHold()).toBeNull()
    expect(harness.ports.forward).toHaveBeenCalledWith(album)
    expect(harness.ports.forward.mock.invocationCallOrder[0])
      .toBeGreaterThan(harness.music.release.mock.invocationCallOrder[0])
    expect(usePartyPlaybackStore.getState().mode).toBe('idle')
  })

  it('offers no add for media the party cannot play', async () => {
    const harness = await playingJam()

    harness.controller.route({
      action: 'load',
      media: {
        kind: 'video',
        publicId: 'videoArrival000000001',
      },
      position: 0,
      desiredState: 'playing',
    })

    expect(usePartyPlaybackStore.getState().pendingStart?.addable).toBe(false)
  })

  it('resamples the clock and seeks once to the party position when a hidden tab is shown again', async () => {
    const harness = await playingJam()
    harness.music.seek.mockClear()
    // The page was suspended for a minute, and the song stood still meanwhile.
    harness.advance(60_000)
    harness.socket.clock.serverNow.mockReturnValue(null)

    document.dispatchEvent(new Event('visibilitychange'))
    expect(harness.socket.clock.restart).toHaveBeenCalledOnce()
    harness.tick()
    await settle()
    expect(harness.music.seek).not.toHaveBeenCalled()

    harness.socket.clock.serverNow.mockReturnValue(SERVER_NOW + 60_000)
    harness.tick()
    await settle()

    expect(harness.music.seek).toHaveBeenCalledOnce()
    expect(harness.music.seek.mock.calls[0][0]).toBeGreaterThanOrEqual(190)
  })

  it('applies the member\'s own volume here and keeps it from the personal session', async () => {
    const harness = await playingJam()

    expect(harness.controller.route({ action: 'volume', volume: 0.4 })).toBe(true)

    expect(harness.ports.applyVolume).toHaveBeenCalledWith(0.4)
  })

  it('reports that no stream is free while the party refuses one, and a normal health once a start succeeds', async () => {
    const refusal = Object.assign(new Error('Request failed with status code 409'), {
      isAxiosError: true,
      response: {
        status: 409,
        data: {
          error: {
            message: 'No stream is free for this party. Try again when another member stops playing.',
            code: 409,
            details: { reason: 'party_no_stream_free' },
          },
        },
      },
    })
    follow(partyState({ members: [member()] }))
    const harness = startController()
    harness.video.load.mockRejectedValueOnce(refusal)
    await vi.waitFor(() => expect(harness.video.load).toHaveBeenCalledOnce())
    await settle()

    harness.tick()

    expect(harness.socket.report).toHaveBeenLastCalledWith(expect.objectContaining({
      deviceId: DEVICE,
      itemId: 'itemArrival0000000001',
      health: 'no_stream',
      loaded: false,
    }))
    expect(harness.ports.notify).toHaveBeenCalledExactlyOnceWith(
      'No stream is free for this party. Try again when another member stops playing.',
      'error',
    )

    // The next start waits a while instead of asking again on every step of the loop.
    harness.advance(1_000)
    harness.tick()
    expect(harness.video.load).toHaveBeenCalledOnce()

    harness.advance(4_000)
    harness.tick()
    await vi.waitFor(() => expect(harness.video.play).toHaveBeenCalled())
    await settle()

    expect(harness.video.load).toHaveBeenCalledTimes(2)
    const health = harness.socket.report.mock.lastCall?.[0].health
    expect(['in_sync', 'catching_up']).toContain(health)
    expect(harness.ports.notify).toHaveBeenCalledOnce()
  })

  it('joins a watch party within its last second without playing the video from the start', async () => {
    // The party stands at 6959.5 s of a 6960 s video.
    follow(partyState({
      anchorPosition: 6949.5,
      members: [member()],
    }))
    const harness = startController()
    await vi.waitFor(() => expect(harness.video.play).toHaveBeenCalled())

    expect(harness.video.load).toHaveBeenCalledWith(
      'videoArrival000000001',
      PARTY_ID,
      6959.5,
      expect.any(AbortSignal),
    )
    // The seek lead stops short of the end, so the video plays its last half second.
    expect(harness.video.seek.mock.calls[0][0]).toBeLessThanOrEqual(6959.9)

    harness.video.state.position = 6960
    harness.video.state.ended = true
    harness.video.state.paused = true
    harness.video.play.mockClear()
    harness.advance(2_000)
    harness.tick()
    await settle()

    expect(harness.video.play).not.toHaveBeenCalled()
    expect(harness.socket.report).toHaveBeenLastCalledWith(expect.objectContaining({
      ended: true,
    }))
  })
})
