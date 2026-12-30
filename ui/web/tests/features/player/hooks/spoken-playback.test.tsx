import { act, cleanup, renderHook } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import type { ReactNode } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setPartyPlaybackHold } from '@/features/party/services/party-playback-hold'
import { partyMusicOutput } from '@/features/party/services/party-media-outputs'
import { useAudioPlayback } from '@/features/player/hooks/use-audio-playback'
import { PLAYER_ACTIONS } from '@/features/player/player-actions'
import { FakeAudio } from '@/features/player/services/__tests__/fake-audio'
import type { ListeningPositions, ListeningReport } from '@/features/player/services/listening-positions'
import { backToMusic, playSpokenItem, provideListeningPositions, spokenControls } from '@/features/player/services/spoken-controls'
import { registerPlayerHandlers } from '@/features/player/stores/player-handlers'
import { usePlayerStore, type Track } from '@/features/player/stores/player-store'
import { getCurrentTime, spokenTime, updateTime } from '@/features/player/stores/player-time-tracker'
import { useSpokenStore } from '@/features/player/stores/spoken-store'
import { spokenItemWithChapters } from '@/features/session/__tests__/spoken-item-fixture'
import { getPlaybackAdapter } from '@/features/session/services/playback-execution'
import { PLAYBACK_CONNECTION_KEY, PLAYBACK_SESSION_KEY } from '@/features/session/services/playback-session-coordinator'
import type { PlaybackSnapshotResource } from '@/shared/api-client/gen/endpoints'
import { mediator } from '@/shared/lib/mediator/bus'
import { startPlaybackSession } from '../../../e2e/audio-graph/playback-session'

const processor = vi.hoisted(() => ({
  isActive: true,
  passive: false,
  setVolume: vi.fn(),
  setMuted: vi.fn(),
  getActiveSource: vi.fn(() => 'A'),
  instantSwap: vi.fn(),
  crossfadeToInactive: vi.fn(),
  cancelCrossfade: vi.fn(),
  resetProgramme: vi.fn(),
  suspendNormalization: vi.fn(),
}))
vi.mock('@/features/player/services/audio-service', () => ({
  audioService: {
    initialize: vi.fn(),
    connectDualAudioElements: vi.fn(async () => undefined),
    resumeContextIfNeeded: vi.fn(async () => undefined),
    setPlayingState: vi.fn(),
    fenceOutput: vi.fn(),
    rearmOutput: vi.fn(),
    getProcessor: () => processor,
    destroy: vi.fn(),
  },
}))
vi.mock('@/features/player/services/activity-service', () => ({ activityService: { recordPlay: vi.fn(async () => undefined) } }))
vi.mock('@/shared/api-client/keepalive-request', () => ({
  prepareKeepaliveRequest: vi.fn(async () => null),
  sendKeepaliveRequest: vi.fn(),
  onPageDeparture: () => () => undefined,
  onAccessTokenChange: () => () => undefined,
}))

const book = spokenItemWithChapters([60, 60, 60])
const songs: Track[] = ['one', 'two', 'three', 'four', 'five', 'six'].map(id => ({ publicId: id, title: id, available: true, duration: 200 }))

vi.mock('@/shared/api-client/gen/endpoints', async importOriginal => ({
  ...(await importOriginal<typeof import('@/shared/api-client/gen/endpoints')>()),
  postStreamDelivery: vi.fn(async ({ kind, id }: { kind: string; id: string }) => ({
    kind: 'original',
    url: `/${kind === 'spoken' ? 'book' : 'songs'}/${id}?id=${id}`,
  })),
  getGetSpokenItemShowQueryOptions: (itemId: string, options: { query: object }) => ({
    queryKey: ['book', itemId],
    queryFn: async () => ({ data: book }),
    ...options.query,
  }),
  useGetSpokenItemShow: () => ({ data: { data: book } }),
}))

let elements: FakeAudio[]
let reports: ListeningReport[]
let client: QueryClient
let stops: (() => void)[]
const RealAudio = globalThis.Audio

const heard = () => usePlayerStore.getState().audioElement as unknown as FakeAudio
const other = () => elements.find(element => element !== heard())!
const flush = () => act(async () => { await vi.advanceTimersByTimeAsync(0) })

async function listen(seconds: number): Promise<void> {
  await act(async () => {
    for (let quarter = 0; quarter < seconds * 4; quarter++) {
      heard().playQuarter()
      await vi.advanceTimersByTimeAsync(250)
    }
  })
}

/** What the server tells of this tab, which plays the media. */
function tell(media: PlaybackSnapshotResource['media'], currentTrackIndex = 4): void {
  act(() => {
    client.setQueryData<Partial<PlaybackSnapshotResource>>(PLAYBACK_SESSION_KEY, {
      revision: 1,
      media,
      queue: songs.map(song => song.publicId),
      currentTrackIndex,
      position: 0,
      desiredState: 'playing',
      observedState: 'playing',
      activeIncarnationId: 'tab',
      activeDestinationId: 'device',
      destinations: [],
      transfer: null,
    })
  })
}

async function playBook(time = 0): Promise<void> {
  tell({ kind: 'spoken', publicId: book.publicId })
  await act(async () => { await playSpokenItem(book.publicId, time) })
}

beforeEach(async () => {
  vi.useFakeTimers({ now: new Date('2026-12-30T08:00:00Z') })
  vi.clearAllMocks()
  const lengths = new Map([
    ...book.files.map(({ publicId, duration }) => [`/book/${publicId}`, duration] as const),
    ...songs.map(({ publicId }) => [`/songs/${publicId}`, 200] as const),
  ])
  elements = []
  globalThis.Audio = class {
    constructor() {
      const element = new FakeAudio(lengths)
      elements.push(element)
      return element
    }
  } as unknown as typeof Audio
  reports = []
  const positions: ListeningPositions = {
    state: async () => ({ position: null, finishedAt: null, speed: 1.5, updatedAt: null }),
    defaultSpeed: async () => 1,
    report: async (_itemId, report) => { reports.push(report) },
    reportPath: () => '/position',
    saveSpeed: async () => undefined,
  }
  updateTime(0)
  useSpokenStore.getState().close()
  usePlayerStore.setState({
    queue: songs, currentIndex: 4, currentTrack: songs[4], isPlaying: false, leftSong: null,
    crossfadeEnabled: true, crossfadeDuration: 5, repeat: 'one', shuffle: false, volume: 60, muted: false,
  })
  stops = [provideListeningPositions(positions), startPlaybackSession()]
  client = new QueryClient()
  client.setQueryData(PLAYBACK_CONNECTION_KEY, { endpoint: { incarnationId: 'tab' }, connected: true, error: null })
  renderHook(() => useAudioPlayback(), {
    wrapper: ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
  })
  tell({ kind: 'song', publicId: 'five' })
  await act(async () => { usePlayerStore.getState().playTrack(songs[4], songs) })
  await listen(42)
})

afterEach(() => {
  cleanup()
  setPartyPlaybackHold(null)
  stops.forEach(stop => stop())
  vi.useRealTimers()
  globalThis.Audio = RealAudio
})

describe('a book beside a queue of songs', () => {
  it('leaves the queue at its fifth song, which goes on where it was left', async () => {
    expect(getCurrentTime()).toBeCloseTo(42, 5)
    await playBook(30)
    await listen(10)

    expect(spokenTime.current()).toBeCloseTo(45, 5)
    expect(usePlayerStore.getState()).toMatchObject({ currentIndex: 4, currentTrack: songs[4], isPlaying: false })
    expect(getCurrentTime()).toBeCloseTo(42, 5)

    await act(async () => { await backToMusic() })
    tell({ kind: 'song', publicId: 'five' })
    await flush()
    expect(heard().src).toContain('/songs/five')
    expect(heard()).toMatchObject({ paused: true, playbackRate: 1 })
    expect(heard().currentTime).toBeCloseTo(42, 5)
    expect(usePlayerStore.getState()).toMatchObject({ currentIndex: 4, isPlaying: false })
    expect(useSpokenStore.getState().item).toBeNull()
    expect(reports.at(-1)).toMatchObject({ file: 'part1', offsetMs: 45_000 })
    expect(elements.every(element => !element.src.includes('/book/'))).toBe(true)
  })

  it('goes from file to file without a crossfade, a repeat or a levelled volume', async () => {
    await playBook(50)
    const first = heard()
    await listen(8)

    expect(heard()).not.toBe(first)
    expect(heard().src).toContain('/book/part2')
    expect(heard()).toMatchObject({ playbackRate: 1.5, preservesPitch: true, paused: false })
    expect(processor.instantSwap).toHaveBeenCalled()
    expect(processor.crossfadeToInactive).not.toHaveBeenCalled()
    expect(processor.suspendNormalization).toHaveBeenLastCalledWith(true)
  })

  it('gives the level of songs back with the first song', async () => {
    await playBook()
    await act(async () => { usePlayerStore.getState().playTrack(songs[0], songs) })

    expect(processor.suspendNormalization).toHaveBeenLastCalledWith(false)
    expect(heard().src).toContain('/songs/one')
    expect(heard()).toMatchObject({ playbackRate: 1, paused: false })
  })

  it('stops the session when it has ended', async () => {
    await playBook(170)
    await listen(8)

    expect(getPlaybackAdapter('spoken')!.observe()).toMatchObject({ observedState: 'stopped', position: 180 })
    expect(reports.at(-1)).toMatchObject({ file: 'part3', offsetMs: 60_000 })
  })

  it('stops the session at the end of the chapter', async () => {
    await playBook(50)
    spokenControls.setSleep('chapter')
    await listen(8)

    expect(getPlaybackAdapter('spoken')!.observe()).toMatchObject({ observedState: 'paused', position: 60 })
    expect(useSpokenStore.getState().sleep).toBeNull()
  })

  it('falls silent when a station starts', async () => {
    registerPlayerHandlers()
    await playBook()
    await act(async () => { mediator.dispatch(PLAYER_ACTIONS.PAUSE, { reason: 'radio-started' }, 'test') })

    expect(elements.every(element => element.paused)).toBe(true)
    expect(getPlaybackAdapter('spoken')!.observe().observedState).toBe('paused')
  })
})

describe('a jam that starts while a book is open', () => {
  it('takes the elements, and the book finds its place again afterwards', async () => {
    await playBook(30)
    await listen(2)
    await act(async () => { await spokenControls.setPlaying(false) })
    act(() => {
      setPartyPlaybackHold({ partyId: 'party', takes: 'song' })
      partyMusicOutput()!.claim()
    })
    expect(elements.every(element => element.src === '')).toBe(true)
    const { observe, prepare } = getPlaybackAdapter('spoken')!
    expect(observe()).toMatchObject({ observedState: 'paused', position: 33 })
    await expect(prepare({
      media: { kind: 'spoken', publicId: book.publicId },
      queue: [],
      currentTrackIndex: 0,
      position: 0,
      desiredState: 'playing',
    }, new AbortController().signal)).rejects.toThrow('The party plays in this tab')

    act(() => {
      partyMusicOutput()!.release()
      setPartyPlaybackHold(null)
    })
    expect(getCurrentTime()).toBeCloseTo(42, 5)
    await act(async () => { await spokenControls.setPlaying(true) })
    expect(heard().src).toContain('/book/part1')
    expect(heard().currentTime).toBeCloseTo(33, 5)
    expect(other().paused).toBe(true)
  })
})
