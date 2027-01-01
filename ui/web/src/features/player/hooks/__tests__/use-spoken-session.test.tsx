import { act, cleanup, renderHook } from '@testing-library/react'
import { QueryClient, QueryClientProvider } from '@tanstack/react-query'
import { AxiosError, AxiosHeaders, type InternalAxiosRequestConfig } from 'axios'
import type { ReactNode } from 'react'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { invalidateCorrectedAudiobooks } from '@/features/audiobooks/api/audiobook-cache'
import { spokenItemWithChapters } from '@/features/session/__tests__/spoken-item-fixture'
import { registerPlaybackIntentHandler, type PlaybackIntent } from '@/features/session/services/playback-execution'
import { PLAYBACK_CONNECTION_KEY, PLAYBACK_SESSION_KEY } from '@/features/session/services/playback-session-coordinator'
import { AXIOS_INSTANCE } from '@/shared/api-client/axios-instance'
import { getGetSpokenItemShowQueryKey, type PlaybackSnapshotResource } from '@/shared/api-client/gen/endpoints'
import { playSpokenItem } from '../../services/spoken-controls'
import { spokenTime } from '../../stores/player-time-tracker'
import { useSpokenStore } from '../../stores/spoken-store'
import { loadSpokenItem, useSpokenSession } from '../use-spoken-session'

vi.mock('@/shared/live/transport', () => ({ authenticatedTransport: {} }))

const book = spokenItemWithChapters([600, 600])

let client: QueryClient
let intents: PlaybackIntent[]
let unregister: () => void

/** What the server says about the session, which the phone plays unless told otherwise. */
async function tell(overrides: Partial<PlaybackSnapshotResource> = {}): Promise<void> {
  await act(async () => {
    client.setQueryData<Partial<PlaybackSnapshotResource>>(PLAYBACK_SESSION_KEY, {
      revision: 1,
      media: { kind: 'spoken', publicId: book.publicId },
      position: 100,
      rate: 1.5,
      desiredState: 'playing',
      observedState: 'playing',
      activeIncarnationId: 'phone',
      activeDestinationId: 'pocket',
      destinations: [],
      ...overrides,
    })
    await vi.advanceTimersByTimeAsync(0)
  })
}

const sleepAtChapterEnd = (chapterEnd: number) => act(() => {
  useSpokenStore.getState().setSleep({ choice: 'chapter', endsAt: null, chapterEnd })
})

const pass = (milliseconds: number) => act(async () => { await vi.advanceTimersByTimeAsync(milliseconds) })

const { adapter } = AXIOS_INSTANCE.defaults

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2026-12-30T08:00:00Z') })
  intents = []
  unregister = registerPlaybackIntentHandler(async (intent) => { intents.push(intent) })
  client = new QueryClient({ defaultOptions: { queries: { retry: false } } })
  client.setQueryData(getGetSpokenItemShowQueryKey(book.publicId), { data: book })
  client.setQueryData(PLAYBACK_CONNECTION_KEY, { endpoint: { incarnationId: 'tab' }, connected: true, error: null })
  useSpokenStore.getState().close()
  renderHook(() => useSpokenSession(), {
    wrapper: ({ children }: { children: ReactNode }) => <QueryClientProvider client={client}>{children}</QueryClientProvider>,
  })
})

afterEach(() => {
  cleanup()
  AXIOS_INSTANCE.defaults.adapter = adapter
  unregister()
  vi.useRealTimers()
})

it('moves the time of a book that another device plays at its rate', async () => {
  await tell()
  expect(useSpokenStore.getState()).toMatchObject({ item: book, isPlaying: true, rate: 1.5 })
  await pass(20_000)

  expect(spokenTime.current()).toBeCloseTo(130, 0)
})

it('stands still with the device, and knows when the book was last heard', async () => {
  await tell()
  await pass(10_000)
  await tell({ observedState: 'paused', desiredState: 'paused', position: 115 })
  await pass(60_000)

  expect(spokenTime.current()).toBe(115)
  expect(useSpokenStore.getState()).toMatchObject({ isPlaying: false, heardAt: Date.parse('2026-12-30T08:00:10Z') })
})

it('leaves the time to the player when this tab plays', async () => {
  await tell({ activeIncarnationId: 'tab' })
  spokenTime.update(333)
  await pass(5_000)

  expect(useSpokenStore.getState().item).toBe(book)
  expect(spokenTime.current()).toBe(333)
})

it('pauses the other device at the end of the chapter for the sleep timer', async () => {
  await tell({ position: 597 })
  sleepAtChapterEnd(600)
  await pass(1_000)
  expect(intents).toEqual([])

  await pass(1_500)
  expect(intents).toEqual([{ action: 'pause' }])
  expect(useSpokenStore.getState().sleep).toBeNull()
})

it('pauses the other device when its report lies just past the end of the chapter', async () => {
  await tell({ position: 590, rate: 1 })
  sleepAtChapterEnd(600)
  await pass(9_750)
  await tell({ position: 600.2, rate: 1 })

  expect(intents).toEqual([{ action: 'pause' }])
})

it('waits for the end of another chapter after the other device was moved to it', async () => {
  await tell({ position: 100, rate: 1 })
  sleepAtChapterEnd(600)
  await pass(5_000)
  await tell({ position: 700, rate: 1 })
  await pass(5_000)

  expect(intents).toEqual([])
  expect(useSpokenStore.getState().sleep?.chapterEnd).toBe(1200)
})

it('forgets the timer for the last chapter when the other device came to the end of the book', async () => {
  await tell({ position: 1199, rate: 1 })
  sleepAtChapterEnd(1200)
  await pass(1_000)
  await tell({ position: 1200, observedState: 'stopped', desiredState: 'stopped' })

  expect(useSpokenStore.getState().sleep).toBeNull()
  expect(intents).toEqual([])
})

it('reads a book again after a correction when it is opened, and not before', async () => {
  const longer = spokenItemWithChapters([600, 600, 600])
  const request = vi.fn(async (config: InternalAxiosRequestConfig) => (
    { config, data: { data: longer }, status: 200, statusText: '', headers: new AxiosHeaders() }
  ))
  AXIOS_INSTANCE.defaults.adapter = request
  await tell()
  await act(async () => { await invalidateCorrectedAudiobooks(client) })
  act(() => { window.dispatchEvent(new Event('visibilitychange')) })
  await pass(1_000)
  expect(useSpokenStore.getState().item).toBe(book)
  expect(request).not.toHaveBeenCalled()

  await expect(loadSpokenItem(client, book.publicId, new AbortController().signal)).resolves.toMatchObject({ duration: 1800 })
})

it('closes the book when the session holds something else', async () => {
  await tell()
  await tell({ media: { kind: 'song', publicId: 'song' } })

  expect(useSpokenStore.getState().item).toBeNull()
})

describe('an episode whose file the server has to get', () => {
  const answerOf = (config: InternalAxiosRequestConfig, status: number, data: unknown) => (
    { config, data, status, statusText: '', headers: new AxiosHeaders() }
  )

  it('is read again once another device plays it', async () => {
    const episode = { ...book, publicId: 'old-pier' }
    let isHere = false
    const request = vi.fn(async (config: InternalAxiosRequestConfig) => {
      if (isHere) return answerOf(config, 200, { data: episode })
      const refusal = answerOf(config, 409, { error: { code: 409, message: 'No file', details: { reason: 'file_awaited' } } })
      throw new AxiosError('Conflict', AxiosError.ERR_BAD_REQUEST, config, null, refusal)
    })
    AXIOS_INSTANCE.defaults.adapter = request
    const media = { kind: 'spoken', publicId: 'old-pier' } as const
    await tell({ media, desiredState: 'paused', observedState: 'paused' })
    await pass(1_000)
    expect(request).toHaveBeenCalledOnce()
    expect(useSpokenStore.getState().item).toBeNull()

    isHere = true
    await tell({ media })
    await pass(1_000)
    expect(useSpokenStore.getState()).toMatchObject({ item: episode, isPlaying: true })
  })

  it('does not take play away from another device that began meanwhile', async () => {
    const samples: string[] = []
    AXIOS_INSTANCE.defaults.adapter = async (config) => {
      samples.push(config.method ?? '')
      return answerOf(config, 200, { data: { state: 'asked', percent: null, failure: null } })
    }
    await tell({ desiredState: 'paused', observedState: 'paused' })
    playSpokenItem('old-pier', undefined, 'episode')
    await pass(1_500)
    expect(useSpokenStore.getState().wait).toEqual({ state: 'getting', percent: null })

    await tell({ media: { kind: 'song', publicId: 'song' } })
    await pass(5_000)
    expect(useSpokenStore.getState()).toMatchObject({ startingId: null, wait: null })
    expect(samples).toEqual(['post', 'get'])
    expect(intents).toEqual([])
  })
})
