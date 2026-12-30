import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { spokenItem, spokenItemWithChapters } from '@/features/session/__tests__/spoken-item-fixture'
import type { SpokenItemResource } from '@/shared/api-client/gen/endpoints'
import { spokenTime } from '../../stores/player-time-tracker'
import { useSpokenStore } from '../../stores/spoken-store'
import type { ListeningPlace } from '../listening-positions'
import { MediaCompatibilityError } from '../media-delivery'
import type { SpokenSource } from '../spoken-delivery'
import { SpokenPlayer } from '../spoken-player'
import { FakeAudio } from './fake-audio'

const { liveness } = vi.hoisted(() => ({ liveness: vi.fn() }))
vi.mock('../server-liveness', () => ({ probeServerLiveness: liveness }))

const PATIENCE_MS = 5_000

let lengths: Map<string, number>
let first: FakeAudio
let second: FakeAudio
let heard: FakeAudio
let source: ReturnType<typeof vi.fn<(audio: HTMLAudioElement, fileId: string, signal: AbortSignal, failed?: string) => Promise<SpokenSource>>>
let reporter: { play: ReturnType<typeof vi.fn<(place: ListeningPlace) => void>>; stand: ReturnType<typeof vi.fn<(place: ListeningPlace) => void>>; close: ReturnType<typeof vi.fn<() => void>> }
let ended: ReturnType<typeof vi.fn<(reason: 'item' | 'sleep') => void>>
let failed: ReturnType<typeof vi.fn<(error: unknown) => void>>
let switches: number
let player: SpokenPlayer

const address = (fileId: string) => `/original/${fileId}`

/** Listens for so many seconds. */
async function listen(seconds: number): Promise<void> {
  for (let quarter = 0; quarter < seconds * 4; quarter++) {
    heard.playQuarter()
    await vi.advanceTimersByTimeAsync(250)
  }
}

/** `longer` is how much longer than the server's length the browser finds each file. */
async function open(item: SpokenItemResource, time: number, rate = 1, longer = 0): Promise<void> {
  for (const { publicId, duration } of item.files) lengths.set(address(publicId), duration + longer)
  player.open(item, time, rate)
  await player.settle(PATIENCE_MS)
}

async function play(): Promise<void> {
  player.play()
  await player.settle(PATIENCE_MS)
}

/** Waits as long as a command does for something that takes the server minutes. */
async function losePatience(): Promise<void> {
  const settled = player.settle(PATIENCE_MS)
  await vi.advanceTimersByTimeAsync(PATIENCE_MS)
  await settled
}

beforeEach(() => {
  vi.useFakeTimers({ now: new Date('2026-12-30T08:00:00Z') })
  liveness.mockReset().mockResolvedValue('up')
  lengths = new Map()
  first = new FakeAudio(lengths)
  second = new FakeAudio(lengths)
  heard = first
  switches = 0
  source = vi.fn(async (_audio, fileId) => ({ url: address(fileId), kind: 'original' as const }))
  reporter = { play: vi.fn(), stand: vi.fn(), close: vi.fn() }
  ended = vi.fn()
  failed = vi.fn()
  useSpokenStore.getState().close()
  player = new SpokenPlayer({
    output: {
      elements: [first, second] as unknown as [HTMLAudioElement, HTMLAudioElement],
      active: () => heard as unknown as HTMLAudioElement,
      switchTo: (audio) => {
        heard = audio as unknown as FakeAudio
        switches++
      },
      take: () => undefined,
      release: () => undefined,
      connect: async () => undefined,
      setPlaying: () => undefined,
    },
    source,
    reporter: () => reporter,
    ended,
    failed,
  })
})

afterEach(() => {
  player.dispose()
  vi.useRealTimers()
})

describe('a book of many files', () => {
  it('continues in the middle of a later file and tells the time in the book', async () => {
    const book = spokenItem(Array.from({ length: 40 }, () => 1800))
    await open(book, 16 * 1800 + 720)
    await play()
    await listen(2)

    expect(first.src).toBe('https://baander.app/original/part17')
    expect(first.currentTime).toBeCloseTo(722, 5)
    expect(spokenTime.current()).toBeCloseTo(16 * 1800 + 722, 5)
    expect(player.observe()).toEqual({ observedState: 'playing', position: 16 * 1800 + 722, rate: 1 })
  })

  it('goes on in the other element, which has loaded the next file before the first one ends', async () => {
    await open(spokenItem([60, 60]), 20, 1.5)
    await play()
    await listen(1)
    expect(second.loads).toEqual(['https://baander.app/original/part2'])
    expect(second.paused).toBe(true)

    await listen(26)
    expect(heard).toBe(second)
    expect(switches).toBe(1)
    expect(first.ended).toBe(true)
    expect(second.playbackRate).toBe(1.5)
    expect(second.preservesPitch).toBe(true)
    expect(spokenTime.current()).toBeCloseTo(60 + second.currentTime, 5)
    expect(second.loads).toHaveLength(1)
    expect(failed).not.toHaveBeenCalled()
  })

  it('does not load a file ahead that is far away', async () => {
    await open(spokenItem([600, 60]), 0)
    await play()
    await listen(5)

    expect(second.loads).toEqual([])
  })

  it('opens the next file for a time that lies in it', async () => {
    const book = spokenItemWithChapters([600, 600])
    await open(book, 100)
    await play()
    player.seek(600)
    await player.settle(PATIENCE_MS)

    expect(first.src).toBe('https://baander.app/original/part2')
    expect(first.currentTime).toBe(0)
    expect(first.paused).toBe(false)
    expect(reporter.stand).toHaveBeenLastCalledWith({ file: 'part2', offsetMs: 0 })
  })

  it('ends with its last file, at its full length', async () => {
    await open(spokenItem([60, 10]), 65)
    await play()
    await listen(6)

    expect(ended).toHaveBeenCalledExactlyOnceWith('item')
    expect(player.observe()).toMatchObject({ observedState: 'paused', position: 70 })
    expect(reporter.stand).toHaveBeenLastCalledWith({ file: 'part2', offsetMs: 10_000 })
  })

  it('begins again when it is played after its end', async () => {
    await open(spokenItem([60, 10]), 69)
    await play()
    await listen(2)
    await play()

    expect(heard.src).toBe('https://baander.app/original/part1')
    expect(player.observe()).toMatchObject({ observedState: 'playing', position: 0 })
  })

  it('waits for the server when the next file is not there yet, and goes on by itself', async () => {
    await open(spokenItem([10, 60]), 0)
    source.mockImplementation(async () => { throw new Error('offline') })
    await play()
    await listen(10)
    expect(useSpokenStore.getState().status).toBe('reconnecting')

    source.mockImplementation(async (_audio, fileId) => ({ url: address(fileId), kind: 'original' }))
    await vi.advanceTimersByTimeAsync(5_000)
    expect(useSpokenStore.getState().status).toBe('ready')
    expect(player.observe()).toMatchObject({ observedState: 'playing', position: 10 })
    expect(heard.src).toBe('https://baander.app/original/part2')
  })
})

it('plays a file whose length the browser learns only while it plays', async () => {
  await open(spokenItem([60]), 0, 1, -60)
  await play()

  expect(heard.paused).toBe(false)
  expect(ended).not.toHaveBeenCalled()
})

describe.each([
  ['shorter', -0.004],
  ['longer', 0.004],
  ['as long', 0],
])('files that are %s in the browser than on the server', (_, longer) => {
  it('end with a skip to the end, and do not begin again', async () => {
    await open(spokenItem([60, 10.01]), 65, 1, longer)
    await play()
    await listen(1)
    player.seek(70.01)
    await player.settle(PATIENCE_MS)
    await listen(1)

    expect(ended).toHaveBeenCalledExactlyOnceWith('item')
    expect(player.observe()).toMatchObject({ observedState: 'paused', position: 70.01 })
    expect(reporter.stand).toHaveBeenLastCalledWith({ file: 'part2', offsetMs: 10_010 })
    expect(reporter.stand).not.toHaveBeenCalledWith({ file: 'part2', offsetMs: 0 })
  })

  it('stand at the end after a skip in a pause, and begin again from there', async () => {
    await open(spokenItem([60, 10.01]), 65, 1, longer)
    player.seek(70.01)
    await player.settle(PATIENCE_MS)
    expect(ended).not.toHaveBeenCalled()
    player.pause()
    expect(player.observe().position).toBe(70.01)

    await play()
    expect(player.observe()).toMatchObject({ observedState: 'playing', position: 0 })
    expect(heard.src).toBe('https://baander.app/original/part1')
  })

  it('go on with the next file after a skip to the very end of one', async () => {
    await open(spokenItem([60.01, 60]), 50, 1, longer)
    await play()
    player.seek(60.009)
    await player.settle(PATIENCE_MS)
    await listen(1)

    expect(heard.src).toBe('https://baander.app/original/part2')
    expect(player.observe().observedState).toBe('playing')
    expect(player.observe().position).toBeGreaterThan(60.01)
  })

  it('go on with the next chapter after the sleep timer stopped at the end of a file', async () => {
    await open(spokenItemWithChapters([60.01, 60]), 58, 1, longer)
    useSpokenStore.getState().setSleep({ choice: 'chapter', endsAt: null, chapterEnd: 60.01 })
    await play()
    await listen(3)
    expect(ended).toHaveBeenCalledExactlyOnceWith('sleep')
    useSpokenStore.getState().setSleep(null)
    // The session answers the stop with its own pause.
    player.pause()
    expect(player.observe().position).toBe(60.01)

    await play()
    expect(heard.src).toBe('https://baander.app/original/part2')
    expect(heard.currentTime).toBe(0)
    expect(heard.paused).toBe(false)
  })
})

describe('the rate', () => {
  it('is set again on every file that is loaded, with its pitch kept', async () => {
    await open(spokenItem([600, 600]), 0, 1.5)
    await play()
    expect(first).toMatchObject({ playbackRate: 1.5, preservesPitch: true })

    player.setRate(2)
    expect(first.playbackRate).toBe(2)
    player.seek(700)
    await player.settle(PATIENCE_MS)
    expect(first.loads).toHaveLength(2)
    expect(first).toMatchObject({ playbackRate: 2, preservesPitch: true })
    expect(useSpokenStore.getState().rate).toBe(2)
  })
})

describe('a file that the server is still converting', () => {
  beforeEach(() => {
    source.mockImplementation(async (_audio, fileId) => ({ url: address(fileId), kind: 'encoded' }))
  })

  it('is prepared until it can be sought, in silence and without a report', async () => {
    lengths.set(address('part1'), 36_000)
    player.open(spokenItem([36_000]), 7200, 1)
    player.play()
    await losePatience()
    expect(useSpokenStore.getState().status).toBe('preparing')
    expect(first.loads).toEqual([])

    await vi.advanceTimersByTimeAsync(10 * 60_000)
    expect(player.observe()).toMatchObject({ observedState: 'playing', position: 7200 })
    player.pause()
    expect(reporter.play).not.toHaveBeenCalled()
    expect(reporter.stand).not.toHaveBeenCalled()
    expect(useSpokenStore.getState().status).toBe('ready')

    source.mockClear()
    await vi.advanceTimersByTimeAsync(60_000)
    expect(source).not.toHaveBeenCalled()

    player.play()
    source.mockImplementation(async (_audio, fileId) => ({ url: address(fileId), kind: 'cached' }))
    await vi.advanceTimersByTimeAsync(5_000)
    expect(useSpokenStore.getState().status).toBe('ready')
    expect(first.currentTime).toBe(7200)
    expect(first.paused).toBe(false)
  })

  it('plays from its beginning meanwhile, and cannot leave it before it is complete', async () => {
    await open(spokenItem([36_000]), 0)
    await play()
    expect(first.paused).toBe(false)

    player.seek(7200)
    await vi.advanceTimersByTimeAsync(1_000)
    expect(useSpokenStore.getState().status).toBe('preparing')
    expect(first.paused).toBe(true)
    expect(spokenTime.current()).toBe(7200)
  })

  it('keeps the stored position when a second seek takes the place of the first', async () => {
    await open(spokenItem([36_000]), 0)
    await play()
    player.seek(7200)
    player.seek(10_800)
    await vi.advanceTimersByTimeAsync(60_000)

    expect(useSpokenStore.getState().status).toBe('preparing')
    expect(reporter.stand).not.toHaveBeenCalled()
  })

  it('waits for a conversion that has not begun, also at the beginning', async () => {
    source.mockImplementation(async () => ({ url: null, kind: 'encoded' }))
    lengths.set(address('part1'), 36_000)
    player.open(spokenItem([36_000]), 0, 1)
    player.play()
    await losePatience()
    expect(useSpokenStore.getState().status).toBe('preparing')
    expect(first.loads).toEqual([])

    source.mockImplementation(async (_audio, fileId) => ({ url: address(fileId), kind: 'encoded' }))
    await vi.advanceTimersByTimeAsync(5_000)
    expect(first.paused).toBe(false)
  })

  it('has the file after it converted as soon as it plays', async () => {
    await open(spokenItem([36_000, 36_000]), 0)
    await play()

    expect(source.mock.calls.map(([, fileId]) => fileId)).toEqual(['part1', 'part2'])
  })
})

describe('the reports', () => {
  it('say where play stopped, also when the browser stopped it', async () => {
    await open(spokenItem([600]), 100)
    await play()
    await listen(3)
    expect(reporter.play).toHaveBeenLastCalledWith({ file: 'part1', offsetMs: 103_000 })

    heard.pause()
    await vi.advanceTimersByTimeAsync(0)
    expect(reporter.stand).toHaveBeenCalledExactlyOnceWith({ file: 'part1', offsetMs: 103_000 })
    expect(player.observe().observedState).toBe('paused')
    expect(useSpokenStore.getState()).toMatchObject({ isPlaying: false, heardAt: Date.now() })
  })

  it('do not repeat a place where nothing was heard', async () => {
    await open(spokenItem([600]), 100)
    player.pause()
    player.stop()

    expect(reporter.stand).not.toHaveBeenCalled()
  })

  it('save the place in one book before another one opens', async () => {
    await open(spokenItem([600]), 100)
    await play()
    await listen(1)
    await open({ ...spokenItem([600]), publicId: 'spokenItem00000000002' }, 0)

    expect(reporter.stand).toHaveBeenCalledExactlyOnceWith({ file: 'part1', offsetMs: 101_000 })
    expect(reporter.close).toHaveBeenCalledOnce()
  })
})

describe('the end of the chapter for the sleep timer', () => {
  const sleepAt = (chapterEnd: number) => useSpokenStore.getState().setSleep({ choice: 'chapter', endsAt: null, chapterEnd })

  it('stops play there, also when the rate changes meanwhile', async () => {
    const book = spokenItem([600], [{ title: 'One', start: 0, end: 110 }, { title: 'Two', start: 110, end: 600 }])
    await open(book, 100)
    sleepAt(110)
    await play()
    await listen(2)
    player.setRate(2)
    await listen(6)

    expect(ended).toHaveBeenCalledExactlyOnceWith('sleep')
    expect(player.observe()).toMatchObject({ observedState: 'paused', position: 110 })
    expect(heard.paused).toBe(true)
  })

  it('stops before the next file when the chapter ends with its file', async () => {
    await open(spokenItemWithChapters([60, 60]), 55)
    sleepAt(60)
    await play()
    await listen(8)

    expect(ended).toHaveBeenCalledExactlyOnceWith('sleep')
    expect(second.paused).toBe(true)
    expect(player.observe().position).toBe(60)

    await play()
    expect(heard.src).toBe('https://baander.app/original/part2')
  })

  it('means the chapter that a seek went to', async () => {
    await open(spokenItemWithChapters([60, 60, 60]), 10)
    sleepAt(60)
    await play()
    player.seek(110)
    await player.settle(PATIENCE_MS)
    await listen(11)

    expect(player.observe().position).toBe(120)
    expect(ended).toHaveBeenCalledExactlyOnceWith('sleep')
  })
})

describe('the same book opened again', () => {
  it('waits for the end of the chapter that was chosen, and keeps the end after a small step back', async () => {
    const book = spokenItemWithChapters([60, 60, 60])
    await open(book, 65)
    useSpokenStore.getState().setSleep({ choice: 'chapter', endsAt: null, chapterEnd: 120 })
    await open(book, 55)
    expect(useSpokenStore.getState().sleep?.chapterEnd).toBe(120)

    await open(book, 120)
    expect(useSpokenStore.getState().sleep?.chapterEnd).toBe(180)
    await open(book, 0)
    expect(useSpokenStore.getState().sleep?.chapterEnd).toBe(60)
  })

  it('plays the file that a time names after the book got a new first one', async () => {
    const before = spokenItem([600, 600])
    await open(before, 700)
    await play()
    await listen(1)
    const files = [{ publicId: 'joined', start: 0, duration: 600 }, ...before.files.map(file => ({ ...file, start: file.start + 600 }))]
    await open({ ...before, duration: 1800, files }, 700)
    await listen(1)

    expect(heard.src).toBe('https://baander.app/original/part1')
    expect(reporter.play).toHaveBeenLastCalledWith({ file: 'part1', offsetMs: 101_000 })
  })

  it('stays in the file that plays when only its place in the book changed, and goes on with the new next one', async () => {
    const before = spokenItem([600, 600])
    await open(before, 590)
    await play()
    await listen(1)
    expect(second.src).toBe('https://baander.app/original/part2')
    const [one, two] = before.files
    const files = [one, { publicId: 'inserted', start: 600, duration: 60 }, { ...two, start: 660 }]
    await open({ ...before, duration: 1260, files }, 591)
    await listen(10)

    expect(first.loads).toHaveLength(1)
    expect(heard.src).toBe('https://baander.app/original/inserted')
    expect(player.observe().position).toBeCloseTo(601, 5)
  })
})

describe('what goes wrong', () => {
  it('asks again for a stream that broke off, and goes on at the same second', async () => {
    await open(spokenItem([600]), 100)
    await play()
    await listen(5)
    first.fail('network')
    await vi.advanceTimersByTimeAsync(0)

    expect(first.loads).toHaveLength(2)
    expect(source.mock.lastCall?.[3]).toBeUndefined()
    expect(first.currentTime).toBeCloseTo(105, 5)
    expect(first.paused).toBe(false)
  })

  it('negotiates again for a source that is refused, as after its address has expired', async () => {
    await open(spokenItem([600]), 100)
    await play()
    first.fail('unsupported')
    await vi.advanceTimersByTimeAsync(0)

    expect(first.loads).toHaveLength(2)
    expect(source.mock.lastCall?.[3]).toBeUndefined()
    expect(first.paused).toBe(false)
  })

  it('takes the original that the server offers after a copy failed', async () => {
    source.mockImplementationOnce(async () => ({ url: '/copy/part1', kind: 'copy' }))
    lengths.set(address('part1'), 600)
    player.open(spokenItem([600]), 100, 1)
    player.play()
    await vi.advanceTimersByTimeAsync(0)
    first.fail('unsupported')
    await vi.advanceTimersByTimeAsync(0)

    expect(first.loads).toEqual(['https://baander.app/copy/part1', 'https://baander.app/original/part1'])
    expect(source.mock.lastCall?.[3]).toBeUndefined()
    expect(first.paused).toBe(false)
  })

  it('tells the server about a source that is refused twice in a row while the server is there', async () => {
    await open(spokenItem([600]), 100)
    await play()
    first.fail('unsupported')
    await vi.advanceTimersByTimeAsync(0)
    first.fail('unsupported')
    await vi.advanceTimersByTimeAsync(0)

    expect(source.mock.lastCall?.[3]).toBe('https://baander.app/original/part1')
  })

  it('does not hold a refusal of yesterday against the source', async () => {
    await open(spokenItem([600]), 100)
    await play()
    first.fail('unsupported')
    await vi.advanceTimersByTimeAsync(0)
    player.pause()
    await vi.advanceTimersByTimeAsync(24 * 3_600_000)
    await play()
    first.fail('unsupported')
    await vi.advanceTimersByTimeAsync(0)

    expect(source.mock.lastCall?.[3]).toBeUndefined()
    expect(first.paused).toBe(false)
  })

  it('takes refusals for an outage while the server is away', async () => {
    liveness.mockResolvedValue('down')
    await open(spokenItem([600]), 100)
    await play()
    first.fail('unsupported')
    await vi.advanceTimersByTimeAsync(0)
    first.fail('unsupported')
    await vi.advanceTimersByTimeAsync(0)

    expect(source.mock.lastCall?.[3]).toBeUndefined()
  })

  it('asks again for a stream that stands still without an error', async () => {
    await open(spokenItem([600]), 100)
    await play()
    first.dispatchEvent(new Event('waiting'))
    await vi.advanceTimersByTimeAsync(10_000)

    expect(first.loads).toHaveLength(2)
    expect(first.paused).toBe(false)
  })

  it('asks again when the server takes a request and sends nothing', async () => {
    player.open(spokenItem([600]), 100, 1)
    player.play()
    await vi.advanceTimersByTimeAsync(80_000)
    expect(first.loads.length).toBeGreaterThan(1)

    lengths.set(address('part1'), 600)
    await vi.advanceTimersByTimeAsync(80_000)
    expect(player.observe()).toMatchObject({ observedState: 'playing', position: 100 })
    expect(first.paused).toBe(false)
  })

  it('says why a file cannot play, and keeps the time', async () => {
    source.mockRejectedValue(new MediaCompatibilityError('audio_too_long_to_convert'))
    player.open(spokenItem([600]), 100, 1)

    await expect(player.settle(PATIENCE_MS)).rejects.toMatchObject({ reason: 'audio_too_long_to_convert' })
    expect(player.observe()).toMatchObject({ observedState: 'paused', position: 100 })
  })

  it('tells of a failure that came after whoever asked had stopped waiting', async () => {
    source.mockImplementation(async (_audio, fileId) => ({ url: address(fileId), kind: 'encoded' }))
    player.open(spokenItem([36_000]), 7200, 1)
    player.play()
    await losePatience()
    const refusal = new MediaCompatibilityError('audio_codec_unsupported')
    source.mockRejectedValue(refusal)
    await vi.advanceTimersByTimeAsync(5_000)

    expect(failed).toHaveBeenCalledWith(refusal)
    expect(useSpokenStore.getState()).toMatchObject({ isPlaying: false, status: 'ready' })
  })

  it('takes the time that moves for play when the browser does not say that it plays', async () => {
    await open(spokenItem([600]), 100)
    first.play = () => {
      first.paused = false
      return new Promise(() => undefined)
    }
    player.play()
    const settled = player.settle(PATIENCE_MS)
    await vi.advanceTimersByTimeAsync(0)
    first.playQuarter()

    await expect(settled).resolves.toBeUndefined()
    expect(vi.getMockedSystemTime()).toEqual(new Date('2026-12-30T08:00:00Z'))
    expect(player.observe()).toMatchObject({ observedState: 'playing', position: 100.25 })
  })

  it('asks for a tap when the browser wants one', async () => {
    await open(spokenItem([600]), 100)
    first.refusesPlay = new DOMException('Play needs a gesture.', 'NotAllowedError')
    player.play()
    await expect(player.settle(PATIENCE_MS)).rejects.toThrow('Play needs a gesture.')
    expect(useSpokenStore.getState().status).toBe('tap-to-resume')

    first.refusesPlay = null
    await play()
    expect(useSpokenStore.getState()).toMatchObject({ isPlaying: true, status: 'ready' })
  })
})

describe('the elements', () => {
  it('are free for songs after the player lets go, and it finds its place again', async () => {
    await open(spokenItem([600]), 100, 1.5)
    await play()
    await listen(2)
    player.yield()

    expect(first.src).toBe('')
    expect(first.playbackRate).toBe(1)
    expect(player.observe()).toMatchObject({ observedState: 'paused', position: 103 })

    await play()
    expect(first.currentTime).toBe(103)
    expect(first.playbackRate).toBe(1.5)
  })

  it('keep a song that has replaced a file', async () => {
    await open(spokenItem([600]), 100)
    first.src = '/api/stream/track?id=song'
    player.yield()

    expect(first.src).toBe('https://baander.app/api/stream/track?id=song')
  })
})
