import { beforeEach, describe, expect, it, vi } from 'vitest'
import { spokenItem } from '@/features/session/__tests__/spoken-item-fixture'
import type { PlaybackObservation } from '@/features/session/services/playback-execution'
import type { PlaybackCommandResource, SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { usePlayerStore } from '../../stores/player-store'
import { createSpokenPlaybackAdapter } from '../spoken-playback-adapter'
import type { SpokenPlayer } from '../spoken-player'

const book = spokenItem([600, 600])
const signal = () => new AbortController().signal

function command(type: PlaybackCommandResource['type'], payload: Partial<PlaybackCommandResource['payload']> = {}): PlaybackCommandResource {
  return {
    id: 'command',
    attemptId: 'attempt',
    revision: 1,
    incarnationId: 'tab',
    epoch: 1,
    type,
    expiresAt: '2026-12-30T08:00:20Z',
    payload: {
      media: { kind: 'spoken', publicId: book.publicId },
      queue: ['song1', 'song2'],
      currentTrackIndex: 1,
      position: 700,
      desiredState: 'playing',
      ...payload,
    },
  }
}

let state: PlaybackObservation
let calls: string[]
let item: ReturnType<typeof vi.fn<(itemId: string, signal: AbortSignal) => Promise<SpokenItemResource>>>

function adapter() {
  const player: Pick<SpokenPlayer, 'observe' | 'holdsItem' | 'open' | 'seek' | 'play' | 'pause' | 'stop' | 'setRate' | 'settle' | 'yield'> = {
    observe: () => state,
    holdsItem: () => calls.some(call => call.startsWith('open')),
    open: (opened, time, rate) => {
      calls.push(`open ${opened.publicId} ${time} ${rate}`)
      state = { ...state, position: time, rate }
    },
    seek: (time) => {
      calls.push(`seek ${time}`)
      state = { ...state, position: time }
    },
    play: () => {
      calls.push('play')
      state = { ...state, observedState: 'playing' }
    },
    pause: () => {
      calls.push('pause')
      state = { ...state, observedState: 'paused' }
    },
    stop: () => {
      calls.push('stop')
      state = { ...state, observedState: 'stopped' }
    },
    setRate: (rate) => {
      calls.push(`rate ${rate}`)
      state = { ...state, rate }
    },
    settle: async () => undefined,
    yield: () => { calls.push('yield') },
  }

  return createSpokenPlaybackAdapter({ player: player as SpokenPlayer, item, recoversLocally: true })
}

beforeEach(() => {
  calls = []
  state = { observedState: 'stopped', position: 0, rate: 1 }
  item = vi.fn(async () => book)
  usePlayerStore.getState().runtimeActions.applyPreferences({ volume: 60, muted: false })
})

describe('the commands of a playback session for a book', () => {
  it('load it at a time and a rate, and play it', async () => {
    const observation = await adapter().execute(command('load', { rate: 1.5 }), signal())

    expect(calls).toEqual(['pause', `open ${book.publicId} 700 1.5`, 'play'])
    expect(observation).toEqual({ observedState: 'playing', position: 700, rate: 1.5, volume: 0.6 })
  })

  it.each([
    ['paused', ['pause', `open ${book.publicId} 700 1`]],
    ['stopped', ['pause', `open ${book.publicId} 700 1`, 'stop']],
  ] as const)('load it %s', async (desiredState, expected) => {
    await adapter().execute(command('start', { desiredState }), signal())

    expect(calls).toEqual(expected)
  })

  it('play what is open, and open it first after the page was loaded again', async () => {
    const spoken = adapter()
    await spoken.execute(command('play', { rate: 1.25 }), signal())
    await spoken.execute(command('play'), signal())

    expect(calls).toEqual(['pause', `open ${book.publicId} 700 1.25`, 'play', 'play'])
  })

  it('answer a rate with the rate, and a volume with the volume', async () => {
    const spoken = adapter()

    await expect(spoken.execute(command('rate', { rate: 2.05 }), signal())).resolves.toMatchObject({ rate: 2.05 })
    await expect(spoken.execute(command('volume', { volume: 0.25 }), signal())).resolves.toMatchObject({ volume: 0.25 })
  })

  it('leave the queue of songs to the session', async () => {
    await adapter().execute(command('queue', { queue: ['song3'] }), signal())

    expect(calls).toEqual([])
  })

  it('stop another item before the new one is there, and leave it stopped when that fails', async () => {
    item.mockImplementation(async () => {
      expect(calls).toEqual(['pause'])
      throw new Error('unavailable')
    })
    const spoken = adapter()
    state = { observedState: 'playing', position: 14, rate: 1 }

    await expect(spoken.execute(command('load'), signal())).rejects.toThrow('unavailable')
    expect(spoken.observe().observedState).toBe('paused')
    expect(spoken.holds!(book.publicId)).toBe(false)
  })

  it('go on without a stop in the item that plays', async () => {
    const spoken = adapter()
    await spoken.execute(command('load'), signal())
    calls.splice(0, 1)
    await spoken.execute(command('load', { position: 100 }), signal())

    expect(calls).not.toContain('pause')
  })

  it('start nothing once they were given up', async () => {
    const effect = new AbortController()
    item.mockImplementation(async () => {
      effect.abort()
      return book
    })

    await expect(adapter().execute(command('load'), effect.signal)).rejects.toThrow()
    expect(calls).toEqual(['pause'])
  })
})
