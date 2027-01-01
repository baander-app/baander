import { toast } from 'sonner'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { setPartyPlaybackHold } from '@/features/party/services/party-playback-hold'
import { spokenItem } from '@/features/session/__tests__/spoken-item-fixture'
import { registerPlaybackIntentHandler, requestPlayback, type PlaybackIntent } from '@/features/session/services/playback-execution'
import { pausePlaybackForRadio } from '@/features/session/services/playback-session-coordinator'
import type { PodcastEpisodeFileResource, SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { synchronizeOwnership } from '@/shared/live/ownership'
import { spokenTime } from '../../stores/player-time-tracker'
import { useSpokenStore } from '../../stores/spoken-store'
import type { ListeningPositions, ListeningState } from '../listening-positions'
import { playSpokenItem, provideListeningPositions, spokenControls } from '../spoken-controls'

vi.mock('sonner', () => ({ toast: { error: vi.fn() } }))
vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))
const { get, post } = vi.hoisted(() => ({ get: vi.fn(), post: vi.fn() }))
vi.mock('@/shared/api-client/axios-instance', () => ({ AXIOS_INSTANCE: { get, post } }))

const NOW = new Date('2026-12-30T08:00:00Z')
const EPISODE = 'old-pier'
const media = { kind: 'spoken' as const, publicId: EPISODE }
const untouched: ListeningState = { position: null, finishedAt: null, speed: null, updatedAt: null }

const episode: SpokenItemResource = {
  ...spokenItem([3_480]),
  publicId: EPISODE,
  files: [{ publicId: EPISODE, start: 0, duration: 3_480 }],
}

/** What the server says about the file whenever it is asked. */
let file: PodcastEpisodeFileResource
let intents: PlaybackIntent[]
let kept: ListeningState
let cleanup: (() => void)[]

const store = () => useSpokenStore.getState()
const pass = (milliseconds: number) => vi.advanceTimersByTimeAsync(milliseconds)
const play = () => playSpokenItem(EPISODE, undefined, 'episode')

beforeEach(() => {
  vi.useFakeTimers({ now: NOW })
  vi.mocked(toast.error).mockReset()
  synchronizeOwnership('ghita')
  file = { state: 'asked', percent: null, failure: null }
  post.mockReset().mockImplementation(async () => ({ data: { data: file } }))
  get.mockReset().mockImplementation(async () => ({ data: { data: file } }))
  intents = []
  kept = untouched
  const positions: ListeningPositions = {
    state: async () => kept,
    defaultSpeed: async () => 1.25,
    report: async () => undefined,
    reportPath: () => '/position',
    saveSpeed: async () => undefined,
  }
  cleanup = [
    provideListeningPositions(positions),
    registerPlaybackIntentHandler(async (intent) => { intents.push(intent) }),
  ]
  store().close()
  spokenTime.update(0)
})

afterEach(() => {
  spokenControls.closeFailure()
  cleanup.forEach(stop => stop())
  vi.useRealTimers()
})

describe('an episode whose file the server has to get', () => {
  it('shows how far that is, and plays from the place that the member has by then', async () => {
    play()
    await pass(0)
    expect(store()).toMatchObject({ startingId: EPISODE, wait: { state: 'getting', percent: null } })
    file = { ...file, state: 'fetching', percent: 42 }
    await pass(1_000)
    expect(store().wait).toEqual({ state: 'getting', percent: 42 })
    expect(intents).toEqual([])

    // The member listens on another device meanwhile.
    kept = { ...untouched, position: { file: EPISODE, offsetMs: 600_000, timeMs: 600_000 }, updatedAt: NOW.toISOString() }
    file = { ...file, state: 'kept', percent: null }
    await pass(1_000)

    expect(intents).toEqual([{ action: 'load', media, position: 600, rate: 1.25, desiredState: 'playing' }])
    expect(store()).toMatchObject({ startingId: null, wait: null })
  })

  it('tells that the file is here until the episode plays', async () => {
    cleanup.push(registerPlaybackIntentHandler(() => new Promise(resolve => { setTimeout(resolve, 2_000) })))
    play()
    await pass(0)
    file = { ...file, state: 'kept' }
    await pass(1_000)
    expect(store().wait).toEqual({ state: 'here' })

    await pass(2_000)
    expect(store().wait).toBeNull()
  })

  it('says nothing of a file that is here already', async () => {
    file = { ...file, state: 'kept' }
    const waits = vi.fn()
    cleanup.push(useSpokenStore.subscribe(({ wait }) => { if (wait !== null) waits() }))
    await play()

    expect(intents).toHaveLength(1)
    expect(waits).not.toHaveBeenCalled()
  })

  it('is asked for once by two quick presses, and given up by a later one', async () => {
    play()
    await pass(200)
    await spokenControls.endStart()
    await pass(2_000)
    expect(store().wait).toEqual({ state: 'getting', percent: null })
    expect(post).toHaveBeenCalledOnce()

    await spokenControls.endStart()
    expect(store()).toMatchObject({ startingId: null, wait: null })
  })

  it.each<[string, () => unknown]>([
    ['a song', () => requestPlayback({ action: 'load', media: { kind: 'song', publicId: 'song' } })],
    ['Pause', () => requestPlayback({ action: 'pause' })],
    ['a station', () => pausePlaybackForRadio()],
    ['a party', () => setPartyPlaybackHold({ partyId: 'party', takes: 'song' })],
    ['a sign-out', () => synchronizeOwnership(null)],
  ])('is given up for %s, and does not play when it arrives later', async (_, action) => {
    play()
    await pass(1_500)
    action()
    setPartyPlaybackHold(null)
    expect(store()).toMatchObject({ startingId: null, wait: null })

    const before = [...intents]
    file = { ...file, state: 'kept' }
    await pass(5_000)
    expect(intents).toEqual(before)
    expect(toast.error).not.toHaveBeenCalled()
  })

  it('makes room for another episode, which alone plays', async () => {
    play()
    await pass(1_500)
    playSpokenItem('ropes', undefined, 'episode')
    await pass(0)
    file = { ...file, state: 'kept' }
    await pass(5_000)

    expect(intents).toMatchObject([{ action: 'load', media: { publicId: 'ropes' } }])
  })

  it('is had again before a long pause in it ends, and not after a short one', async () => {
    store().show(episode)
    store().observe({ isPlaying: false, heardAt: NOW.getTime() })
    spokenTime.update(700)
    await pass(30_000)
    await spokenControls.setPlaying(true)
    expect(post).not.toHaveBeenCalled()

    await pass(26 * 3_600_000)
    spokenControls.setPlaying(true)
    await pass(1_000)
    expect(store()).toMatchObject({ startingId: EPISODE, wait: { state: 'getting' } })
    file = { ...file, state: 'kept' }
    await pass(1_000)
    expect(intents).toEqual([{ action: 'play' }, { action: 'load', media, position: 680, desiredState: 'playing' }])
  })
})

describe('an episode that does not come', () => {
  const FULL = 'There is no room for this episode. An administrator can raise the limit for podcasts.'

  async function fail() {
    playSpokenItem(EPISODE, 90, 'episode')
    await pass(0)
    file = { state: 'failed', percent: null, failure: 'storage_full' }
    await pass(1_000)
  }

  it('says why in place of a notice, and can be tried again from the same place', async () => {
    await fail()
    expect(store()).toMatchObject({ startingId: null, wait: { state: 'failed', message: FULL } })
    expect(toast.error).not.toHaveBeenCalled()

    file = { state: 'kept', percent: null, failure: null }
    await spokenControls.tryAgain()
    expect(intents).toMatchObject([{ action: 'load', media, position: 90 }])
    expect(store().wait).toBeNull()
  })

  it.each<[string, () => unknown]>([
    ['the listener closes it', () => spokenControls.closeFailure()],
    ['something else plays', () => requestPlayback({ action: 'play' })],
    ['the listener signs out', () => synchronizeOwnership(null)],
  ])('is not mentioned any more once %s', async (_, action) => {
    await fail()
    action()

    expect(store().wait).toBeNull()
  })

  it('stays mentioned while the listener pauses or moves in what plays', async () => {
    await fail()
    requestPlayback({ action: 'pause' })
    requestPlayback({ action: 'seek', position: 10 })

    expect(store().wait).toEqual({ state: 'failed', message: FULL })
  })
})
